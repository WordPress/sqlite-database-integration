<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for MySQL JSON functions and operators.
 *
 * The expected values come from MySQL 8.4. The only differences are that MySQL
 * adds a space after "," and ":" in JSON arrays and objects, and that it sorts
 * the keys of objects. SQLite doesn't do so.
 */
class WP_MySQL_On_SQLite_JSON_Tests extends TestCase {
	/** @var WP_MySQL_On_SQLite */
	private $driver;

	public function setUp(): void {
		$this->driver = new WP_MySQL_On_SQLite( 'mysql-on-sqlite:path=:memory:;dbname=wp' );
		$this->driver->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );

		// The "value" column has the same name as a column of SQLite's json_each().
		$this->driver->query( 'CREATE TABLE t (id INT PRIMARY KEY, n INT, s VARCHAR(50), j JSON, value JSON)' );
		$this->driver->query(
			<<<'SQL'
			INSERT INTO t VALUES
				(1, 5, 'a', '{"a":1,"f":false,"n":5,"o":{"k":"v"},"q":"\\"hi\\"","r":1.5,"s":"5","t":true,"z":null,"arr":[1,"x",true,null]}', '[1,2,3]'),
				(2, 10, 'b"c', '{"a":"x","n":10,"o":{},"s":"abc","arr":[]}', '{"a":1}'),
				(3, NULL, NULL, NULL, NULL)
SQL
		);
	}

	public function testUnquotingExtractionOperator(): void {
		$this->assertRowValues(
			array(
				"j->>'$.a'"                        => array( '1', 'x', null ),
				"j->>'$.r'"                        => array( '1.5', null, null ),
				"j->>'$.t'"                        => array( 'true', null, null ),
				"j->>'$.f'"                        => array( 'false', null, null ),
				"j->>'$.z'"                        => array( 'null', null, null ),
				"j->>'$.missing'"                  => array( null, null, null ),
				"j->>'$.arr'"                      => array( '[1,"x",true,null]', '[]', null ),
				"j->>'$.o'"                        => array( '{"k":"v"}', '{}', null ),
				"value->>'$'"                      => array( '[1,2,3]', '{"a":1}', null ),
				// A string that contains quotes keeps them.
				"j->>'$.q'"                        => array( '"hi"', null, null ),
				// The result is a string.
				"JSON_ARRAY(j->>'$.n', j->>'$.o')" => array( '["5","{\"k\":\"v\"}"]', '["10","{}"]', '[null,null]' ),
				"j->>'$.n' + 1"                    => array( '6', '11', null ),
			)
		);
	}

	public function testJsonUnquoteFunction(): void {
		$this->assertValues(
			array(
				'JSON_UNQUOTE(NULL)'                    => null,
				"JSON_UNQUOTE('')"                      => '',
				"JSON_UNQUOTE('abc')"                   => 'abc',
				"JSON_UNQUOTE('\"abc\"')"               => 'abc',
				"JSON_UNQUOTE('\"\"')"                  => '',
				"JSON_UNQUOTE('\"')"                    => '"',
				"JSON_UNQUOTE('\"a\" ')"                => '"a" ',
				"JSON_UNQUOTE('[\"a\"]')"               => '["a"]',
				"JSON_UNQUOTE('null')"                  => 'null',
				// The JSON string contains escape sequences.
				'JSON_UNQUOTE(\'"\\\\u0041\\\\n\\\\"b\\\\""\')' => "A\n\"b\"",
				"JSON_UNQUOTE(JSON_ARRAY('a'))"         => '["a"]',
				"JSON_ARRAY(JSON_UNQUOTE('\"5\"'), JSON_UNQUOTE(JSON_ARRAY(1)))" => '["5","[1]"]',
				"JSON_UNQUOTE(CONCAT('\"', 'a', '\"'))" => 'a',
				"JSON_UNQUOTE((SELECT '\"a\"'))"        => 'a',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_UNQUOTE(s)'      => array( 'a', 'b"c', null ),
				'JSON_UNQUOTE(value)'  => array( '[1,2,3]', '{"a":1}', null ),
				'JSON_UNQUOTE(MAX(s))' => array( 'b"c' ),
			),
			array( 'JSON_UNQUOTE(MAX(s))' => 'FROM t' )
		);
	}

	public function testJsonUnquoteFunctionWithExtraction(): void {
		// These forms are equal to the "->>" operator.
		foreach ( array( "JSON_UNQUOTE(JSON_EXTRACT(j, '%s'))", "json_unquote((json_extract((j), ('%s'))))", "JSON_UNQUOTE(j->'%s')" ) as $format ) {
			$this->assertRowValues(
				array(
					sprintf( $format, '$.a' )       => array( '1', 'x', null ),
					sprintf( $format, '$.t' )       => array( 'true', null, null ),
					sprintf( $format, '$.f' )       => array( 'false', null, null ),
					sprintf( $format, '$.z' )       => array( 'null', null, null ),
					sprintf( $format, '$.q' )       => array( '"hi"', null, null ),
					sprintf( $format, '$.o' )       => array( '{"k":"v"}', '{}', null ),
					sprintf( $format, '$.missing' ) => array( null, null, null ),
				)
			);
		}

		$this->assertRowValues(
			array(
				// Nested extraction.
				"JSON_UNQUOTE(JSON_EXTRACT(j->'$.o', '$.k'))" => array( 'v', null, null ),
				"JSON_UNQUOTE(JSON_EXTRACT(JSON_EXTRACT(j, '$.arr'), '$[2]'))" => array( 'true', null, null ),
				// A path that isn't a literal.
				"JSON_UNQUOTE(JSON_EXTRACT(j, CONCAT('$.', 't')))" => array( 'true', null, null ),
				'JSON_UNQUOTE(JSON_EXTRACT(j, NULL))' => array( null, null, null ),
			)
		);
	}

	public function testConditionalExpressionsWithExtraction(): void {
		$this->assertRowValues(
			array(
				"JSON_UNQUOTE(IFNULL(JSON_EXTRACT(j, '$.t'), 'x'))" => array( 'true', 'x', 'x' ),
				"JSON_UNQUOTE(IFNULL(JSON_EXTRACT(j, '$.z'), ''))" => array( 'null', '', '' ),
				"JSON_UNQUOTE(COALESCE(j->'$.missing', j->'$.q', '-'))" => array( '"hi"', '-', '-' ),
				"JSON_UNQUOTE(IF(id = 1, JSON_EXTRACT(j, '$.f'), s))" => array( 'false', 'b"c', null ),
				"JSON_UNQUOTE(CASE WHEN id = 1 THEN j->'$.s' ELSE 'x' END)" => array( '5', 'x', 'x' ),
				'JSON_UNQUOTE(IF(id = 1, TRUE, s))'       => array( '1', 'b"c', null ),
				"JSON_UNQUOTE(IFNULL(IFNULL(JSON_EXTRACT(j, '$.t'), s), 'x'))" => array( 'true', 'b"c', 'x' ),
				"JSON_TYPE(COALESCE(JSON_EXTRACT(j, '$.s'), JSON_ARRAY()))" => array( 'STRING', 'STRING', 'ARRAY' ),
				"JSON_LENGTH(IFNULL(j->'$.arr', '[]'))"   => array( '4', '0', '0' ),
				"JSON_KEYS(IF(id = 1, j->'$.o', value))"  => array( '["k"]', '["a"]', null ),
				"JSON_VALUE(IFNULL(JSON_EXTRACT(j, '$.t'), '1'), '$')" => array( 'true', '1', '1' ),
				"'x' MEMBER OF(IFNULL(j->'$.arr', '[]'))" => array( '1', '0', '0' ),
			)
		);
	}

	public function testConditionalExpressionsWithJsonAndOtherTypes(): void {
		// MySQL converts the JSON to a string.
		$this->assertRowValues(
			array(
				"JSON_ARRAY(IFNULL(JSON_EXTRACT(j, '$.s'), 'x'))" => array( '["\"5\""]', '["\"abc\""]', '["x"]' ),
				"JSON_ARRAY(IFNULL(j->'$.t', 'x'))" => array( '["true"]', '["x"]', '["x"]' ),
				"JSON_ARRAY(IFNULL(JSON_EXTRACT(j, '$.z'), 'x'))" => array( '["null"]', '["x"]', '["x"]' ),
				"JSON_ARRAY(IF(id = 1, JSON_ARRAY(1), 'x'))" => array( '["[1]"]', '["x"]', '["x"]' ),
			)
		);
	}

	public function testJsonExtractionOperator(): void {
		$this->assertRowValues(
			array(
				"j->'$.a'"      => array( '1', '"x"', null ),
				"j->'$.t'"      => array( 'true', null, null ),
				"j->'$.z'"      => array( 'null', null, null ),
				"j->'$.o'"      => array( '{"k":"v"}', '{}', null ),
				"JSON_ARRAY(j->'$.a', JSON_EXTRACT(j, '$.a'))" => array( '[1,1]', '["x","x"]', '[null,null]' ),
				"MIN(j->'$.t')" => array( 'true' ),
			),
			array( "MIN(j->'$.t')" => 'FROM t WHERE id = 1' )
		);
	}

	public function testExtractionWithSeveralPaths(): void {
		$this->assertRowValues(
			array(
				"JSON_ARRAY(JSON_EXTRACT(j, '$.a', '$.n'))"    => array( '[[1,5]]', '[["x",10]]', '[null]' ),
				"JSON_UNQUOTE(JSON_EXTRACT(j, '$.a', '$.n'))"  => array( '[1,5]', '["x",10]', null ),
				"JSON_LENGTH(JSON_EXTRACT(j, '$.a', '$.n'))"   => array( '2', '2', null ),
			)
		);
	}

	public function testExtractedValuesFromSubqueries(): void {
		$tests = array(
			// Strings and numbers.
			"SELECT JSON_ARRAY(x) FROM (SELECT JSON_EXTRACT(j, '$.s') AS x FROM t WHERE id < 3) q" => array( '["5"]', '["abc"]' ),
			"WITH q AS (SELECT JSON_EXTRACT(j, '$.s') AS x FROM t WHERE id < 3) SELECT JSON_ARRAY(x) FROM q" => array( '["5"]', '["abc"]' ),
			"SELECT JSON_ARRAY(x) FROM (SELECT JSON_EXTRACT(j, '$.n') AS x FROM t WHERE id < 3) q" => array( '[5]', '[10]' ),
			"SELECT JSON_ARRAY(MAX(JSON_EXTRACT(j, '$.s')), MAX(JSON_EXTRACT(j, '$.n'))) FROM t" => array( '["abc",10]' ),
			"SELECT JSON_ARRAY(NULLIF(JSON_EXTRACT(j, '$.s'), 'abc')) FROM t ORDER BY id" => array( '["5"]', '[null]', '[null]' ),
			// Arrays and objects.
			"SELECT JSON_ARRAY(x) FROM (SELECT JSON_EXTRACT(j, '$.o') AS x FROM t WHERE id < 3) q" => array( '[{"k":"v"}]', '[{}]' ),
			"SELECT JSON_LENGTH(x) FROM (SELECT JSON_EXTRACT(j, '$.arr') AS x FROM t WHERE id < 3) q" => array( '4', '0' ),
			// The "->" operator returns JSON also in SQLite.
			"SELECT JSON_ARRAY(x) FROM (SELECT j->'$.s' AS x FROM t WHERE id < 3) q" => array( '["5"]', '["abc"]' ),
			"SELECT JSON_ARRAY(x) FROM (SELECT j->'$.t' AS x FROM t WHERE id < 3) q" => array( '[true]', '[null]' ),
			"SELECT JSON_ARRAY(NULLIF(j->'$.s', 'x')) FROM t ORDER BY id" => array( '["5"]', '["abc"]', '[null]' ),
			// Scalar subqueries.
			"SELECT JSON_ARRAY((SELECT JSON_EXTRACT(j, '$.s') FROM t WHERE id = 1))" => array( '["5"]' ),
			"SELECT JSON_ARRAY((SELECT JSON_EXTRACT(j, '$.t') FROM t WHERE id = 1))" => array( '[true]' ),
			"SELECT JSON_ARRAY((SELECT JSON_EXTRACT(j, '$.z') FROM t WHERE id = 1))" => array( '[null]' ),
			"SELECT JSON_TYPE((SELECT JSON_EXTRACT(j, '$.s') FROM t WHERE id = 1))" => array( 'STRING' ),
		);
		foreach ( $tests as $query => $expected ) {
			$this->assertSame( $expected, $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	public function testJsonColumnsFromSubqueries(): void {
		$tests = array(
			// UNION returns JSON only when all of its queries do.
			'SELECT JSON_ARRAY(x) FROM (SELECT value AS x FROM t WHERE id = 2 UNION ALL SELECT s FROM t WHERE id = 1) q' => array( '["{\"a\":1}"]', '["a"]' ),
			'SELECT JSON_ARRAY(x) FROM (SELECT s AS x FROM t WHERE id = 1 UNION ALL SELECT value FROM t WHERE id = 2) q' => array( '["a"]', '["{\"a\":1}"]' ),
			'SELECT JSON_ARRAY(x) FROM (SELECT value AS x FROM t WHERE id = 1 UNION ALL SELECT JSON_ARRAY(1)) q' => array( '[[1,2,3]]', '[[1]]' ),
			'SELECT JSON_ARRAY(x) FROM (SELECT NULL AS x UNION ALL SELECT value FROM t WHERE id = 1) q' => array( '[null]', '[[1,2,3]]' ),
			// The position of a column.
			'WITH q (a, b) AS (SELECT * FROM (SELECT s, value FROM t WHERE id = 1) p) SELECT JSON_ARRAY(a, b) FROM q' => array( '["a",[1,2,3]]' ),
			'WITH q (a, b, c, d, e) AS (SELECT * FROM t WHERE id = 1) SELECT JSON_ARRAY(a, b, c, e) FROM q' => array( '[1,5,"a",[1,2,3]]' ),
			'SELECT JSON_ARRAY(q.value) FROM (SELECT t2.s AS s2, t.* FROM t JOIN t AS t2 ON t2.id = t.id WHERE t.id = 1) q' => array( '[[1,2,3]]' ),
			"SELECT JSON_ARRAY(x) FROM (SELECT value AS 'x' FROM t WHERE id = 1) q" => array( '[[1,2,3]]' ),
			// Nested WITH clauses and recursion.
			'WITH a AS (WITH b AS (SELECT value AS v FROM t WHERE id = 1) SELECT v FROM b) SELECT JSON_ARRAY(v) FROM a' => array( '[[1,2,3]]' ),
			'WITH RECURSIVE r AS (SELECT * FROM t WHERE id = 1 UNION ALL SELECT t.* FROM t JOIN r ON t.id = r.id + 1) SELECT JSON_ARRAYAGG(value) FROM r' => array( '[[1,2,3],{"a":1},null]' ),
			'WITH RECURSIVE r AS (SELECT 1 AS i, value FROM t WHERE id = 1 UNION ALL SELECT i + 1, value FROM r WHERE i < 2) SELECT JSON_ARRAY(i, value) FROM r' => array( '[1,[1,2,3]]', '[2,[1,2,3]]' ),
			// ORDER BY of a nested query, and a column of an outer query.
			'SELECT x FROM (SELECT t.id AS x FROM t ORDER BY JSON_LENGTH(JSON_ARRAY(value, id)), id LIMIT 1) q' => array( '1' ),
			'SELECT (SELECT JSON_ARRAY(t.value, q.i) FROM (SELECT 1 AS i) q) FROM t WHERE id = 1' => array( '[[1,2,3],1]' ),
		);
		foreach ( $tests as $query => $expected ) {
			$this->assertSame( $expected, $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	public function testUnknownColumnsOfSubqueriesWithWildcards(): void {
		// The type of "x" must not be searched in "a" again and again.
		$tests = array(
			'SELECT JSON_ARRAY(x) FROM (SELECT * FROM t) a CROSS JOIN (SELECT 1 AS x) b WHERE a.id = 1' => '[1]',
			"SELECT JSON_ARRAY(TABLE_NAME) FROM (SELECT * FROM information_schema.TABLES) a WHERE TABLE_NAME = 't'" => '["t"]',
		);
		foreach ( $tests as $query => $expected ) {
			$this->assertSame( $expected, $this->driver->query( $query )->fetchColumn(), $query );
		}

		foreach ( array( 'SELECT JSON_ARRAY(a.x) FROM (SELECT * FROM t) a', 'SELECT JSON_ARRAY(x) FROM (SELECT * FROM t) a JOIN t b ON a.id = b.id' ) as $query ) {
			$exception = null;
			try {
				$this->driver->query( $query );
			} catch ( WP_MySQL_On_SQLite_Exception $e ) {
				$exception = $e;
			}
			$this->assertNotNull( $exception, $query );
			$this->assertRegExp( '/column/i', $exception->getMessage() );
		}
	}

	public function testJsonPaths(): void {
		$json = '\'{"a b":{"c.d":"e"},"é":1,"list":["x","y","z"]}\'';
		$this->assertValues(
			array(
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$.\"a b\".\"c.d\"'))" => 'e',
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$ . \"a b\" . \"c.d\" '))" => 'e',
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$.é'))" => '1',
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$.list[1]'))" => 'y',
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$.list[ 1 ]'))" => 'y',
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$.list[9]'))" => null,
				"JSON_UNQUOTE(JSON_EXTRACT($json, '$' '.list' '[0]'))" => 'x',
			)
		);
	}

	public function testUnsupportedJsonPaths(): void {
		$unsupported_paths = array( '$.*', '$.list[*]', '$**.a', '$.list[1 to 2]', '$.list[-1]', '$.', 'list', '' );
		foreach ( $unsupported_paths as $path ) {
			$this->assertQueryError(
				"SELECT JSON_UNQUOTE(JSON_EXTRACT('{}', '$path'))",
				"MySQL query not supported. Cause: JSON path: '$path'"
			);
			$this->assertQueryError(
				"SELECT j->>'$path' FROM t",
				"MySQL query not supported. Cause: JSON path: '$path'"
			);
		}
	}

	public function testJsonPathsWithLastArrayIndex(): void {
		if ( version_compare( $this->driver->get_sqlite_version(), '3.31.0', '<' ) ) {
			$this->markTestSkipped( 'Indexes from the end of an array require SQLite 3.31.0 or newer.' );
		}

		$this->assertValues(
			array(
				"JSON_UNQUOTE(JSON_EXTRACT('[1,2,3]', '$[last]'))" => '3',
				"JSON_UNQUOTE(JSON_EXTRACT('[1,2,3]', '$[last-1]'))" => '2',
				"JSON_UNQUOTE(JSON_EXTRACT('[1,2,3]', '$[ last - 2 ]'))" => '1',
				"JSON_UNQUOTE(JSON_EXTRACT('[1,2,3]', '$[last-3]'))" => null,
				"JSON_UNQUOTE(JSON_EXTRACT('{\"a\":[[1,2]]}', '$.a[last][last]'))" => '2',
			)
		);
	}

	public function testUnquotedJsonComparison(): void {
		$expressions = array( "j->>'$.%s'", "JSON_UNQUOTE(JSON_EXTRACT(j, '$.%s'))" );
		foreach ( $expressions as $format ) {
			$a = sprintf( $format, 'a' );
			$n = sprintf( $format, 'n' );
			$this->assertMatchingIds(
				array(
					// The values are strings.
					"$n = '5'"                            => array( 1 ),
					"$n > '7'"                            => array(),
					"$n BETWEEN '7' AND '9'"              => array(),
					"$n IN ('5', '7')"                    => array( 1 ),
					"$n = CONCAT('1', '0')"               => array( 2 ),
					"$a = 'x'"                            => array( 2 ),
					"$a = 'X'"                            => array(),
					"$a <> 'x'"                           => array( 1 ),
					"$a LIKE 'x%'"                        => array( 2 ),
					"$a IS NULL"                          => array( 3 ),
					// Numbers are compared as numbers.
					"$n = 5"                              => array( 1 ),
					"$n = 5.0"                            => array( 1 ),
					"$n > 7"                              => array( 2 ),
					"7 < $n"                              => array( 2 ),
					"($n) > (7)"                          => array( 2 ),
					"$n >= -1"                            => array( 1, 2 ),
					"$n > 5 + 1"                          => array( 2 ),
					"$n > ABS(-7)"                        => array( 2 ),
					"$n > (SELECT 7)"                     => array( 2 ),
					"$n <> 5"                             => array( 2 ),
					"$n BETWEEN 7 AND 20"                 => array( 2 ),
					"$n NOT BETWEEN 7 AND 20"             => array( 1 ),
					"$n IN (5, 7)"                        => array( 1 ),
					"$n = n"                              => array( 1, 2 ),
					"$n > id"                             => array( 1, 2 ),
					"NOT $n > 7"                          => array( 1 ),
					"$n > 1 AND $n < 7"                   => array( 1 ),
					// A string that isn't a number is converted to 0.
					"$a = 0"                              => array( 2 ),
					sprintf( $format, 't' ) . ' = 1'      => array(),
					sprintf( $format, 't' ) . ' = TRUE'   => array(),
					sprintf( $format, 't' ) . " = 'true'" => array( 1 ),
					"$n = " . sprintf( $format, 's' )     => array( 1 ),
				)
			);
		}

		$this->assertValues(
			array(
				"JSON_UNQUOTE('\"1234567890123456789\"') = 1234567890123456789" => '1',
				"IF(JSON_UNQUOTE('\"10\"') > 9, 'y', 'n')" => 'y',
				"CASE WHEN JSON_UNQUOTE('\"10\"') > 9 THEN 'y' END" => 'y',
			)
		);
	}

	public function testUnquotedJsonComparisonInComplexExpressions(): void {
		$this->assertMatchingIds(
			array(
				"IFNULL(j->>'$.n', 0) > 7"                => array( 2 ),
				"IFNULL(j->>'$.n', 0) = 5"                => array( 1 ),
				"IFNULL(j->>'$.n', 0) IN (5, 7)"          => array( 1 ),
				"IFNULL(j->>'$.n', 0) NOT IN (5, 7)"      => array( 2, 3 ),
				"IFNULL(j->>'$.n', 0) BETWEEN 7 AND 20"   => array( 2 ),
				"IFNULL(j->>'$.n', '') = '5'"             => array( 1 ),
				"COALESCE(NULL, j->>'$.n') > 7"           => array( 2 ),
				"NULLIF(j->>'$.n', '') > 7"               => array( 2 ),
				"IF(id > 0, j->>'$.n', '') > 7"           => array( 2 ),
				"CASE WHEN id > 0 THEN j->>'$.n' END > 7" => array( 2 ),
				"(SELECT j->>'$.n') > 7"                  => array( 2 ),
				"(SELECT MAX(t2.j->>'$.n') FROM t AS t2 WHERE t2.id = t.id) > 7" => array( 2 ),
				"j->>'$.n' IN (5.0, 7)"                   => array( 1 ),
			)
		);

		$queries = array(
			"SELECT id, j->>'$.n' AS price FROM t HAVING price > 7",
			"SELECT id, JSON_UNQUOTE(JSON_EXTRACT(j, '$.n')) AS price FROM t HAVING price > 7 AND price < 20",
			"SELECT id, IFNULL(j->>'$.n', 0) price FROM t HAVING 7 < price",
			"SELECT id FROM (SELECT id, j->>'$.n' AS price FROM t) q WHERE price > 7",
			"SELECT id FROM (SELECT id, j->>'$.n' AS price FROM t) q WHERE q.price BETWEEN 7 AND 20",
			"WITH q AS (SELECT id, j->>'$.n' AS price FROM t) SELECT id FROM q WHERE price > 7",
			"SELECT id, MAX(j->>'$.n') FROM t GROUP BY id HAVING MAX(j->>'$.n') > 7",
			"SELECT id, MAX(j->>'$.n') AS price FROM t GROUP BY id HAVING price > 7",
		);
		foreach ( $queries as $query ) {
			$this->assertSame( array( '2' ), $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}

		// String comparison: '10' < '7'.
		$this->assertSame(
			array(),
			$this->driver->query( "SELECT id, j->>'$.n' AS price FROM t HAVING price > '7'" )->fetchAll( PDO::FETCH_COLUMN )
		);
	}

	public function testUnquotedJsonComparisonWithSeveralValues(): void {
		$this->assertMatchingIds(
			array(
				// IN compares each item separately.
				"j->>'$.n' IN ('x', 5.0)"               => array( 1 ),
				"j->>'$.n' IN (10, '5')"                => array( 1, 2 ),
				"j->>'$.n' NOT IN ('x', 5.0)"           => array( 2 ),
				"j->>'$.n' IN (NULL, 5)"                => array( 1 ),
				"1 = (j->>'$.n' IN (5.0, 'x'))"         => array( 1 ),
				"5 IN (j->>'$.n', 7)"                   => array( 1 ),
				"5 NOT IN (j->>'$.n', 7)"               => array( 2 ),
				"n IN (j->>'$.n')"                      => array( 1, 2 ),
				// BETWEEN compares all values as numbers when one of them is a number.
				"j->>'$.n' BETWEEN '1' AND 6"           => array( 1 ),
				"j->>'$.n' BETWEEN 7 AND n"             => array( 2 ),
				"j->>'$.n' BETWEEN n AND 20"            => array( 1, 2 ),
				"j->>'$.n' BETWEEN ABS(-7) AND 10 + 10" => array( 2 ),
				"7 BETWEEN 1 AND j->>'$.n'"             => array( 2 ),
				"7 BETWEEN j->>'$.n' AND 20"            => array( 1 ),
				"7 NOT BETWEEN 1 AND j->>'$.n'"         => array( 1 ),
			)
		);
	}

	public function testUnquotedJsonComparisonWithNumericColumns(): void {
		$this->driver->query( 'CREATE TABLE numbers (id INT PRIMARY KEY, d DECIMAL(10,2), f DOUBLE, v VARCHAR(20), j JSON)' );
		$this->driver->query( "INSERT INTO numbers VALUES (1, 1.5, 1.5, 'x', '{\"n\":\"x\"}'), (2, 7, 7, '7', '{\"n\":\"10\"}'), (3, 10, 10, '10', '{\"n\":\"10.0\"}')" );
		$tests = array(
			"j->>'$.n' = d"  => array( '3' ),
			"f = j->>'$.n'"  => array( '3' ),
			// A string that isn't a number is converted to 0.
			"j->>'$.n' < d"  => array( '1' ),
			"id > j->>'$.n'" => array( '1' ),
			// A string column.
			"j->>'$.n' = v"  => array( '1' ),
		);
		foreach ( $tests as $condition => $expected ) {
			$this->assertSame(
				$expected,
				$this->driver->query( "SELECT id FROM numbers WHERE $condition ORDER BY id" )->fetchAll( PDO::FETCH_COLUMN ),
				$condition
			);
		}
	}

	public function testUnquotedJsonComparisonWithColumnAliases(): void {
		$queries = array(
			"WITH q (price) AS (SELECT j->>'$.n' FROM t) SELECT price FROM q WHERE price > 7",
			"WITH q AS (SELECT j->>'$.n' AS a FROM t), r AS (SELECT a AS b FROM q) SELECT b FROM r WHERE b > 7",
			"SELECT x FROM (SELECT * FROM (SELECT j->>'$.n' AS x FROM t) a) b WHERE x > 7",
			"SELECT x FROM (SELECT '7' AS x UNION SELECT j->>'$.n' FROM t) q WHERE x > 7",
		);
		foreach ( $queries as $query ) {
			$this->assertSame( array( '10' ), $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}

		// In WHERE, "n" is the table column.
		$this->assertSame(
			array( '5' ),
			$this->driver->query( "SELECT j->>'$.s' AS n FROM t WHERE n = 5" )->fetchAll( PDO::FETCH_COLUMN )
		);
	}

	public function testUnquotedJsonComparisonUsesIndexes(): void {
		$this->driver->query( 'CREATE INDEX n ON t (n)' );
		$queries = array(
			"SELECT j->>'$.id' AS id FROM t WHERE id = 5",
			"SELECT id FROM t WHERE n = 5 AND j->>'$.n' = 5",
			"SELECT id FROM t WHERE n IN (5, 7) AND j->>'$.n' IN (5, 'x')",
			"SELECT a.id FROM t AS a JOIN t AS b ON a.n = b.j->>'$.n' WHERE b.id = 1",
			"SELECT a.id FROM t AS a JOIN (SELECT j->>'$.n' AS n FROM t WHERE id = 1) AS b ON a.n = b.n",
		);
		foreach ( $queries as $query ) {
			$plan = $this->get_query_plan( $query );
			$this->assertRegExp( '/SEARCH/', $plan, $query );
			$this->assertSame( 0, preg_match( '/SCAN (TABLE )?t\b/', $plan ), $query );
		}
	}

	public function testComparisonWithoutJsonIsNotChanged(): void {
		$this->driver->query( "SELECT id FROM t WHERE n = 5 AND s IN ('a', 'b') AND id NOT BETWEEN 2 AND 3" );
		$queries = $this->driver->get_last_sqlite_queries();
		$this->assertCount( 1, $queries );
		$this->assertSame(
			"SELECT `id` FROM `t` WHERE `n` = 5 AND `s` IN ( 'a' , 'b' ) AND `id` NOT BETWEEN 2 AND 3",
			$queries[0]['sql']
		);
	}

	public function testColumnTypesAreLoadedOncePerTable(): void {
		$this->driver->query( "SELECT JSON_OBJECT('a', t.id, 'b', t.n, 'c', t.s, 'd', t.j, 'e', t.value, 'f', x.value) FROM t JOIN t AS x ON x.id = t.id" );
		$queries = array_filter(
			array_column( $this->driver->get_last_sqlite_queries(), 'sql' ),
			function ( string $sql ): bool {
				return false !== strpos( $sql, 'DATA_TYPE' );
			}
		);
		$this->assertCount( 1, $queries );
	}

	public function testUnquotedJsonOrderingAndGrouping(): void {
		// Strings: '10' < '5'.
		$this->assertSame(
			array( '3', '2', '1' ),
			$this->driver->query( "SELECT id FROM t ORDER BY j->>'$.n'" )->fetchAll( PDO::FETCH_COLUMN )
		);
		$this->assertSame(
			array( array( null, '1' ), array( '10', '1' ), array( '5', '1' ) ),
			$this->driver->query( "SELECT j->>'$.n' AS n, COUNT(*) FROM t GROUP BY j->>'$.n' ORDER BY n" )->fetchAll( PDO::FETCH_NUM )
		);
		$this->assertSame(
			array( '2' ),
			$this->driver->query( "SELECT id FROM t GROUP BY id, j HAVING j->>'$.n' > 7" )->fetchAll( PDO::FETCH_COLUMN )
		);
	}

	public function testUnquotedJsonInUpdateAndDelete(): void {
		$this->driver->query( "UPDATE t SET s = j->>'$.s' WHERE j->>'$.n' > 7" );
		$this->assertRowValues( array( 's' => array( 'a', 'abc', null ) ) );

		$this->driver->query( "DELETE FROM t WHERE JSON_UNQUOTE(JSON_EXTRACT(j, '$.t')) = 'true'" );
		$this->assertRowValues( array( 'id' => array( '2', '3' ) ) );
	}

	public function testJsonValueFunction(): void {
		$this->assertRowValues(
			array(
				"JSON_VALUE(j, '$.a')"        => array( '1', 'x', null ),
				"JSON_VALUE(j, '$.r')"        => array( '1.5', null, null ),
				"JSON_VALUE(j, '$.t')"        => array( 'true', null, null ),
				"JSON_VALUE(j, '$.f')"        => array( 'false', null, null ),
				// Unlike with "->>", a JSON null is NULL.
				"JSON_VALUE(j, '$.z')"        => array( null, null, null ),
				"JSON_VALUE(j, '$.missing')"  => array( null, null, null ),
				"JSON_VALUE(j, '$.arr')"      => array( '[1,"x",true,null]', '[]', null ),
				"JSON_VALUE(j, '$.o')"        => array( '{"k":"v"}', '{}', null ),
				"JSON_VALUE(j, '$.q')"        => array( '"hi"', null, null ),
				"JSON_VALUE(j->'$.o', '$.k')" => array( 'v', null, null ),
				"JSON_VALUE(j, '$.n') + 1"    => array( '6', '11', null ),
				"JSON_ARRAY(JSON_VALUE(j, '$.n'), JSON_VALUE(j, '$.o'))" => array( '["5","{\"k\":\"v\"}"]', '["10","{}"]', '[null,null]' ),
			)
		);
		$this->assertMatchingIds(
			array(
				"JSON_VALUE(j, '$.n') = 5"   => array( 1 ),
				"JSON_VALUE(j, '$.n') = '5'" => array( 1 ),
				"JSON_VALUE(j, '$.n') > 7"   => array( 2 ),
				"JSON_VALUE(j, '$.n') > '7'" => array(),
				"JSON_VALUE(j, '$.a') = 'x'" => array( 2 ),
			)
		);

		// Invalid JSON returns NULL.
		$this->assertValues(
			array(
				"JSON_VALUE('abc', '$.a')"   => null,
				"JSON_VALUE('', '$.a')"      => null,
				"JSON_VALUE('{a:1}', '$.a')" => null,
				"JSON_VALUE('[1]', '$[0]')"  => '1',
			)
		);
	}

	public function testJsonTypeFunction(): void {
		$this->assertValues(
			array(
				'JSON_TYPE(NULL)'                  => null,
				"JSON_TYPE('null')"                => 'NULL',
				"JSON_TYPE('true')"                => 'BOOLEAN',
				"JSON_TYPE('false')"               => 'BOOLEAN',
				"JSON_TYPE('-1')"                  => 'INTEGER',
				"JSON_TYPE('1.5')"                 => 'DOUBLE',
				"JSON_TYPE('1e2')"                 => 'DOUBLE',
				"JSON_TYPE('\"a\"')"               => 'STRING',
				"JSON_TYPE('[]')"                  => 'ARRAY',
				"JSON_TYPE('{}')"                  => 'OBJECT',
				'JSON_TYPE(JSON_ARRAY(1))'         => 'ARRAY',
				"JSON_TYPE(CAST('\"a\"' AS JSON))" => 'STRING',
				'JSON_TYPE(CAST(5 AS JSON))'       => 'INTEGER',
				"JSON_TYPE((SELECT '[1]'))"        => 'ARRAY',
				"JSON_ARRAY(JSON_TYPE('1'))"       => '["INTEGER"]',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_TYPE(j)'                             => array( 'OBJECT', 'OBJECT', null ),
				'JSON_TYPE(value)'                         => array( 'ARRAY', 'OBJECT', null ),
				"JSON_TYPE(j->'$.a')"                      => array( 'INTEGER', 'STRING', null ),
				"JSON_TYPE(JSON_EXTRACT(j, '$.a'))"        => array( 'INTEGER', 'STRING', null ),
				"JSON_TYPE(JSON_EXTRACT(j, '$.s'))"        => array( 'STRING', 'STRING', null ),
				"JSON_TYPE(j->'$.t')"                      => array( 'BOOLEAN', null, null ),
				"JSON_TYPE(j->'$.z')"                      => array( 'NULL', null, null ),
				"JSON_TYPE(JSON_EXTRACT(j->'$.o', '$.k'))" => array( 'STRING', null, null ),
				'JSON_TYPE(MAX(value))'                    => array( 'ARRAY' ),
			),
			array( 'JSON_TYPE(MAX(value))' => 'FROM t WHERE id = 1' )
		);
		$this->assertMatchingIds(
			array(
				"JSON_TYPE(j->'$.a') = 'INTEGER'" => array( 1 ),
				"JSON_TYPE(j->'$.a') = 'integer'" => array(),
				'JSON_TYPE(value) IS NULL'        => array( 3 ),
			)
		);
		$this->assertSame(
			array( array( null, '1' ), array( 'ARRAY', '1' ), array( 'OBJECT', '1' ) ),
			$this->driver->query( 'SELECT JSON_TYPE(value) AS type, COUNT(*) FROM t GROUP BY JSON_TYPE(value) ORDER BY type' )->fetchAll( PDO::FETCH_NUM )
		);
	}

	public function testJsonQuoteFunction(): void {
		$this->assertValues(
			array(
				'JSON_QUOTE(NULL)'                   => null,
				"JSON_QUOTE('')"                     => '""',
				"JSON_QUOTE('abc')"                  => '"abc"',
				"JSON_QUOTE('null')"                 => '"null"',
				"JSON_QUOTE('\"null\"')"             => '"\"null\""',
				"JSON_QUOTE('[1, 2]')"               => '"[1, 2]"',
				"JSON_QUOTE('5')"                    => '"5"',
				"JSON_QUOTE('a\\nb\\tc\\\\d/e\\'é')" => '"a\nb\tc\\\\d/e\'é"',
				"JSON_QUOTE('\\Z')"                  => '"\u001a"',
				"JSON_UNQUOTE(JSON_QUOTE('a\"b'))"   => 'a"b',
				"JSON_QUOTE(CONCAT('a', 'b'))"       => '"ab"',
				"JSON_QUOTE(JSON_UNQUOTE('\"5\"'))"  => '"5"',
				// The result is a string, not JSON.
				"JSON_ARRAY(JSON_QUOTE('a'))"        => '["\"a\""]',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_QUOTE(s)'         => array( '"a"', '"b\"c"', null ),
				"JSON_QUOTE(j->>'$.n')" => array( '"5"', '"10"', null ),
			)
		);
		$this->assertMatchingIds( array( "JSON_QUOTE(s) = '\"a\"'" => array( 1 ) ) );
	}

	public function testJsonLengthFunction(): void {
		$this->assertValues(
			array(
				'JSON_LENGTH(NULL)'                        => null,
				"JSON_LENGTH('[]')"                        => '0',
				"JSON_LENGTH('{}')"                        => '0',
				"JSON_LENGTH('5')"                         => '1',
				"JSON_LENGTH('\"abc\"')"                   => '1',
				"JSON_LENGTH('null')"                      => '1',
				"JSON_LENGTH('true')"                      => '1',
				"JSON_LENGTH('[1,[2,3],null]')"            => '3',
				"JSON_LENGTH('{\"a\":1,\"b\":{\"c\":2}}')" => '2',
				"JSON_LENGTH('{\"a\":[1,2]}', '$')"        => '1',
				"JSON_LENGTH('{\"a\":[1,2]}', '$.a')"      => '2',
				"JSON_LENGTH('{\"a\":[1,2]}', '$.a[1]')"   => '1',
				"JSON_LENGTH('{\"a\":[1,2]}', '$.b')"      => null,
				"JSON_LENGTH('{\"a\":[1,2]}', NULL)"       => null,
				"JSON_LENGTH(NULL, '$.a')"                 => null,
				"JSON_LENGTH('{\"a\":[1,2]}', CONCAT('$.', 'a'))" => '2',
				'JSON_LENGTH(JSON_ARRAY(1, 2))'            => '2',
				"JSON_LENGTH((SELECT '[1,2]'))"            => '2',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_LENGTH(value)'                    => array( '3', '1', null ),
				'JSON_LENGTH(t.value)'                  => array( '3', '1', null ),
				"JSON_LENGTH(j, '$.arr')"               => array( '4', '0', null ),
				"JSON_LENGTH(j->'$.arr')"               => array( '4', '0', null ),
				"JSON_LENGTH(JSON_EXTRACT(j, '$.arr'))" => array( '4', '0', null ),
				"JSON_LENGTH(j->'$.s')"                 => array( '1', '1', null ),
				"JSON_LENGTH(j->'$.z')"                 => array( '1', null, null ),
				"JSON_LENGTH(j->'$.o', '$.k')"          => array( '1', null, null ),
				"IF(JSON_LENGTH(value) > 1, 'y', 'n')"  => array( 'y', 'n', 'n' ),
				'(SELECT JSON_LENGTH(value) FROM t AS t2 WHERE t2.id = t.id)' => array( '3', '1', null ),
				'(SELECT JSON_LENGTH(t.value) FROM t AS t2 WHERE t2.id = 3)' => array( '3', '1', null ),
				'SUM(JSON_LENGTH(value))'               => array( '4' ),
			),
			array( 'SUM(JSON_LENGTH(value))' => 'FROM t' )
		);
		$this->assertMatchingIds(
			array(
				'JSON_LENGTH(value) > 1'      => array( 1 ),
				"JSON_LENGTH(j, '$.arr') = 0" => array( 2 ),
				'JSON_LENGTH(value) IS NULL'  => array( 3 ),
				'id IN (SELECT id FROM t WHERE JSON_LENGTH(value) = 1)' => array( 2 ),
			)
		);
		$this->assertSame(
			array( array( '2', '1' ), array( '1', '3' ) ),
			$this->driver->query( 'SELECT id, JSON_LENGTH(value) AS length FROM t HAVING length > 0 ORDER BY length' )->fetchAll( PDO::FETCH_NUM )
		);
	}

	public function testJsonLengthFunctionWithArraysOfAggregates(): void {
		$this->assertAggregates(
			array(
				'JSON_LENGTH(JSON_ARRAY(COUNT(*), MAX(id)))' => '2',
				'JSON_LENGTH(IFNULL(JSON_ARRAYAGG(id), JSON_ARRAY()))' => '3',
			)
		);
		$queries = array(
			'SELECT JSON_ARRAYAGG(id) AS ids FROM t GROUP BY id > 2 HAVING JSON_LENGTH(ids) > 1',
			'SELECT JSON_ARRAYAGG(id) AS ids FROM t GROUP BY id > 2 ORDER BY JSON_LENGTH(ids) DESC LIMIT 1',
		);
		foreach ( $queries as $query ) {
			$this->assertSame( array( '[1,2]' ), $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	public function testJsonKeysFunction(): void {
		$this->assertValues(
			array(
				'JSON_KEYS(NULL)'                         => null,
				"JSON_KEYS('{}')"                         => '[]',
				"JSON_KEYS('[1]')"                        => null,
				"JSON_KEYS('5')"                          => null,
				"JSON_KEYS('null')"                       => null,
				"JSON_KEYS('{\"a\":{\"x\":1}}')"          => '["a"]',
				"JSON_KEYS('{\"a\":{\"x\":1}}', '$.a')"   => '["x"]',
				"JSON_KEYS('{\"a\":{\"x\":1}}', '$.a.x')" => null,
				"JSON_KEYS('{\"a\":{\"x\":1}}', '$.b')"   => null,
				"JSON_KEYS('{\"a\":{\"x\":1}}', NULL)"    => null,
				// MySQL sorts the keys by their length in bytes, and then by their bytes.
				"JSON_KEYS('{\"b\":1,\"é\":2,\"cc\":3,\"a\":4,\"B\":5,\"1\":6}')" => '["1","B","a","b","cc","é"]',
				"JSON_KEYS('{\"a\\\\\"b\":1}')"           => '["a\"b"]',
				// The result is JSON.
				"JSON_ARRAY(JSON_KEYS('{\"a\":1}'))"      => '[["a"]]',
				"JSON_LENGTH(JSON_KEYS('{\"a\":1}'))"     => '1',
				"JSON_UNQUOTE(JSON_EXTRACT(JSON_KEYS('{\"a\":1}'), '$[0]'))" => 'a',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_KEYS(value)'    => array( null, '["a"]', null ),
				"JSON_KEYS(j->'$.o')" => array( '["k"]', '[]', null ),
				"JSON_KEYS(j, '$.o')" => array( '["k"]', '[]', null ),
				'JSON_KEYS(j)'        => array( '["a","f","n","o","q","r","s","t","z","arr"]', '["a","n","o","s","arr"]', null ),
			)
		);
	}

	public function testJsonContainsPathFunction(): void {
		$json = '\'{"a":1,"b":null}\'';
		$this->assertValues(
			array(
				"JSON_CONTAINS_PATH($json, 'one', '$.a')" => '1',
				"JSON_CONTAINS_PATH($json, 'one', '$.b')" => '1',
				"JSON_CONTAINS_PATH($json, 'one', '$.c')" => '0',
				"JSON_CONTAINS_PATH($json, 'one', '$.c', '$.a')" => '1',
				"JSON_CONTAINS_PATH($json, 'one', '$.c', '$.d')" => '0',
				"JSON_CONTAINS_PATH($json, 'all', '$.a', '$.b')" => '1',
				"JSON_CONTAINS_PATH($json, 'all', '$.a', '$.c')" => '0',
				"JSON_CONTAINS_PATH($json, 'ALL', '$.a')" => '1',
				"JSON_CONTAINS_PATH(NULL, 'one', '$.a')"  => null,
				"JSON_CONTAINS_PATH(NULL, 'all', '$.a')"  => null,
				// MySQL checks the paths from left to right, until the result is known.
				"JSON_CONTAINS_PATH($json, 'one', NULL, '$.a')" => null,
				"JSON_CONTAINS_PATH($json, 'one', '$.a', NULL)" => '1',
				"JSON_CONTAINS_PATH($json, 'one', '$.c', NULL)" => null,
				"JSON_CONTAINS_PATH($json, 'all', '$.a', NULL)" => null,
				"JSON_CONTAINS_PATH($json, 'all', '$.c', NULL)" => '0',
				"JSON_CONTAINS_PATH($json, 'one', CONCAT('$.', 'a'))" => '1',
			)
		);
		$this->assertRowValues(
			array(
				"JSON_CONTAINS_PATH(j, 'one', '$.arr[1]')" => array( '1', '0', null ),
				"JSON_CONTAINS_PATH(j->'$.o', 'all', '$.k')" => array( '1', '0', null ),
				"JSON_CONTAINS_PATH(j->'$.t', 'all', '$')" => array( '1', null, null ),
			)
		);
		$this->assertMatchingIds(
			array(
				"JSON_CONTAINS_PATH(j, 'one', '$.t')"     => array( 1 ),
				"NOT JSON_CONTAINS_PATH(j, 'one', '$.t')" => array( 2 ),
				"JSON_CONTAINS_PATH(j, 'all', '$.a', '$.arr') = 1" => array( 1, 2 ),
			)
		);
	}

	public function testJsonMergePatchFunction(): void {
		$this->assertValues(
			array(
				"JSON_MERGE_PATCH('{\"a\":1}', '{\"b\":2}')" => '{"a":1,"b":2}',
				"JSON_MERGE_PATCH('{\"a\":1}', '{\"a\":2}')" => '{"a":2}',
				"JSON_MERGE_PATCH('{\"a\":1}', '{\"a\":null}')" => '{}',
				"JSON_MERGE_PATCH('{\"a\":1}', '{\"b\":2}', '{\"a\":null,\"c\":[1,null]}')" => '{"b":2,"c":[1,null]}',
				"JSON_MERGE_PATCH('{\"b\":{\"x\":1,\"y\":2}}', '{\"b\":{\"x\":null,\"z\":3},\"c\":{\"q\":null}}')" => '{"b":{"y":2,"z":3},"c":{}}',
				"JSON_MERGE_PATCH('5', '{\"a\":{\"b\":null,\"c\":1}}')" => '{"a":{"c":1}}',
				"JSON_MERGE_PATCH('[1,2]', '[3]')"         => '[3]',
				"JSON_MERGE_PATCH('{\"a\":1}', '\"x\"')"   => '"x"',
				"JSON_MERGE_PATCH('{\"a\":1}', 'null')"    => 'null',
				"JSON_MERGE_PATCH('{\"a\":1}', NULL)"      => null,
				"JSON_MERGE_PATCH(NULL, '{\"a\":1}')"      => null,
				'JSON_MERGE_PATCH(NULL, NULL)'             => null,
				// The first value doesn't matter when the patch isn't an object.
				"JSON_MERGE_PATCH(NULL, '5')"              => '5',
				"JSON_MERGE_PATCH(NULL, '[1]', '{\"a\":1}')" => '{"a":1}',
				"JSON_MERGE_PATCH('{\"a\":1}', NULL, '5')" => '5',
				"JSON_MERGE_PATCH('{\"a\":1}', NULL, '{\"b\":1}')" => null,
				"JSON_MERGE_PATCH(JSON_OBJECT('a', 1), JSON_OBJECT('b', JSON_ARRAY(2)))" => '{"a":1,"b":[2]}',
				// The result is JSON.
				"JSON_ARRAY(JSON_MERGE_PATCH('{}', '{\"a\":1}'))" => '[{"a":1}]',
				"JSON_LENGTH(JSON_MERGE_PATCH('{\"a\":1}', '{\"b\":1}'))" => '2',
			)
		);
		$this->assertRowValues(
			array(
				"JSON_MERGE_PATCH(value, '{\"b\":2}')"    => array( '{"b":2}', '{"a":1,"b":2}', null ),
				"JSON_MERGE_PATCH(j->'$.o', '{\"x\":1}')" => array( '{"k":"v","x":1}', '{"x":1}', null ),
				"JSON_MERGE_PATCH('{\"x\":1}', j->'$.t')" => array( 'true', null, null ),
				"JSON_MERGE_PATCH('{\"x\":1}', j->'$.s')" => array( '"5"', '"abc"', null ),
				"JSON_MERGE_PATCH(j->'$.z', '{\"x\":1}')" => array( '{"x":1}', null, null ),
			)
		);

		$this->driver->query( "UPDATE t SET value = JSON_MERGE_PATCH(value, '{\"b\":2}') WHERE id = 2" );
		$this->assertRowValues( array( 'value' => array( '[1,2,3]', '{"a":1,"b":2}', null ) ) );
	}

	public function testJsonMergePatchFunctionWithManyPatches(): void {
		$patches = array();
		for ( $i = 1; $i <= 10; $i++ ) {
			$patches[] = "'{\"p\":$i}'";
		}
		$this->assertValues( array( "JSON_MERGE_PATCH('{\"marker\":1}', " . implode( ', ', $patches ) . ')' => '{"marker":1,"p":10}' ) );

		// The document is evaluated once.
		$queries = $this->driver->get_last_sqlite_queries();
		$sql     = preg_replace( '/ AS `.*`$/', '', end( $queries )['sql'] );
		$this->assertSame( 1, substr_count( $sql, 'marker' ) );
	}

	public function testMemberOfOperator(): void {
		$json = '\'[23,"abc",17,"ab",1.5]\'';
		$this->assertValues(
			array(
				"17 MEMBER OF($json)"                     => '1',
				"'ab' MEMBER OF($json)"                   => '1',
				"1.5 MEMBER OF($json)"                    => '1',
				"7 MEMBER OF($json)"                      => '0',
				"'AB' MEMBER OF($json)"                   => '0',
				"1 MEMBER OF('[1.0]')"                    => '1',
				// There is no conversion between strings and numbers.
				"'17' MEMBER OF($json)"                   => '0',
				"17 MEMBER OF('[\"17\"]')"                => '0',
				// Strings are not equal to other JSON values.
				"'true' MEMBER OF('[true]')"              => '0',
				"'null' MEMBER OF('[null]')"              => '0',
				"'[1,2]' MEMBER OF('[[1,2]]')"            => '0',
				"'[1, 2]' MEMBER OF('[[1,2]]')"           => '0',
				"'{\"a\":1}' MEMBER OF('[{\"a\":1}]')"    => '0',
				// Booleans are not equal to numbers.
				"1 MEMBER OF('[true]')"                   => '0',
				"0 MEMBER OF('[false]')"                  => '0',
				"TRUE MEMBER OF('[1]')"                   => '0',
				"TRUE MEMBER OF('[true]')"                => '1',
				"FALSE MEMBER OF('[false]')"              => '1',
				"TRUE MEMBER OF('[false]')"               => '0',
				"(1 = 1) MEMBER OF('[true]')"             => '1',
				"(1 = 2) MEMBER OF('[true,1,0]')"         => '0',
				"(1 IN (1, 2)) MEMBER OF('[true]')"       => '1',
				"(2 IS NULL) MEMBER OF('[false]')"        => '1',
				"(2 BETWEEN 1 AND 3) MEMBER OF('[true]')" => '1',
				// A scalar is handled as an array with a single value, an object is not.
				"1 MEMBER OF('1')"                        => '1',
				"'a' MEMBER OF('\"a\"')"                  => '1',
				"1 MEMBER OF('{\"a\":1}')"                => '0',
				"1 MEMBER OF('[]')"                       => '0',
				"NULL MEMBER OF('[null]')"                => null,
				'1 MEMBER OF(NULL)'                       => null,
				"'a' MEMBER OF(JSON_ARRAY('a'))"          => '1',
				"(1 + 1) MEMBER OF('[2]')"                => '1',
				"CONCAT('a', 'b') MEMBER OF('[\"ab\"]')"  => '1',
			)
		);
		$this->assertRowValues(
			array(
				'id MEMBER OF(value)'                     => array( '1', '0', null ),
				"s MEMBER OF('[\"a\"]')"                  => array( '1', '0', null ),
				// Column types and collations have no effect.
				"s MEMBER OF('[\"A\"]')"                  => array( '0', '0', null ),
				"n MEMBER OF('[\"5\",10]')"               => array( '0', '1', null ),
				"s MEMBER OF(j->'$.arr')"                 => array( '0', '0', null ),
				"'x' MEMBER OF(JSON_EXTRACT(j, '$.arr'))" => array( '1', '0', null ),
				"TRUE MEMBER OF(j->'$.arr')"              => array( '1', '0', null ),
				"'5' MEMBER OF(j->'$.s')"                 => array( '1', '0', null ),
				"j->>'$.n' MEMBER OF('[\"5\",10]')"       => array( '1', '0', null ),
			)
		);
		$this->assertMatchingIds(
			array(
				'3 MEMBER OF(value)'                   => array( 1 ),
				'NOT 3 MEMBER OF(value)'               => array( 2 ),
				'(3 MEMBER OF(value)) IS NULL'         => array( 3 ),
				"'x' MEMBER OF(j->'$.arr') AND id = 1" => array( 1 ),
			)
		);
	}

	public function testRejectsMemberOfOperatorWithJsonOnTheLeftSide(): void {
		$queries = array(
			"SELECT CAST('[4]' AS JSON) MEMBER OF('[[4]]')",
			"SELECT CONVERT('[4]', JSON) MEMBER OF('[[4]]')",
			"SELECT JSON_ARRAY(4) MEMBER OF('[[4]]')",
			"SELECT (JSON_OBJECT()) MEMBER OF('[{}]')",
			"SELECT COALESCE(JSON_ARRAY(4), NULL) MEMBER OF('[[4]]')",
			"SELECT (SELECT value FROM t WHERE id = 1) MEMBER OF('[[4]]')",
			"SELECT j->'$.a' MEMBER OF('[1]') FROM t",
			"SELECT JSON_EXTRACT(j, '$.a') MEMBER OF('[1]') FROM t",

			// JSON columns.
			"SELECT value MEMBER OF('[1]') FROM t",
			"SELECT VALUE MEMBER OF('[1]') FROM t",
			"SELECT t.value MEMBER OF('[1]') FROM t",
			"SELECT wp.t.value MEMBER OF('[1]') FROM t",
			"SELECT x.value MEMBER OF('[1]') FROM t AS x",
			"SELECT id FROM t WHERE value MEMBER OF('[1]')",
			"SELECT id FROM t GROUP BY id, value HAVING value MEMBER OF('[1]')",
			"SELECT id FROM t ORDER BY value MEMBER OF('[1]')",
			"SELECT a.id FROM t AS a JOIN t AS b ON b.value MEMBER OF('[1]')",
			"SELECT id FROM t WHERE EXISTS (SELECT 1 WHERE value MEMBER OF('[1]'))",
			"SELECT q.x MEMBER OF('[1]') FROM (SELECT value AS x FROM t) AS q",
			"SELECT q.value MEMBER OF('[1]') FROM (SELECT * FROM t) AS q",
			"SELECT q.value MEMBER OF('[1]') FROM (SELECT x.* FROM t AS x) AS q",
			"SELECT q.x MEMBER OF('[1]') FROM (SELECT JSON_ARRAY(1) AS x) AS q",
			"WITH q AS (SELECT value AS x FROM t) SELECT x MEMBER OF('[1]') FROM q",
			"WITH t AS (SELECT * FROM t) SELECT value MEMBER OF('[1]') FROM t",
			"WITH a AS (SELECT * FROM t), b AS (SELECT value AS x FROM a) SELECT x MEMBER OF('[1]') FROM b",
			"UPDATE t SET n = 1 WHERE value MEMBER OF('[1]')",
			"DELETE FROM t WHERE value MEMBER OF('[1]')",
		);
		foreach ( $queries as $query ) {
			$this->assertQueryError(
				$query,
				'MySQL query not supported. Cause: MEMBER OF with a JSON value on the left side'
			);
		}
	}

	public function testMemberOfOperatorWithNamesOfJsonColumns(): void {
		// The columns have the same names as JSON columns, but they don't contain JSON.
		$queries = array(
			"SELECT q.value MEMBER OF('[1]') FROM (SELECT id AS value FROM t) AS q",
			"SELECT value MEMBER OF('[1]') FROM (SELECT id AS value, value AS x FROM t) AS q",
			"SELECT (SELECT value MEMBER OF('[1]') FROM (SELECT 1 AS value) AS q) FROM t WHERE id = 1",
			"WITH t AS (SELECT 1 AS value) SELECT value MEMBER OF('[1]') FROM t",
		);
		foreach ( $queries as $query ) {
			$this->assertSame( '1', $this->driver->query( $query )->fetchColumn(), $query );
		}
	}

	public function testJsonArrayaggFunction(): void {
		$this->assertAggregates(
			array(
				'JSON_ARRAYAGG(n)'                      => '[5,10,null]',
				'JSON_ARRAYAGG(ALL n)'                  => '[5,10,null]',
				'JSON_ARRAYAGG(s)'                      => '["a","b\"c",null]',
				'JSON_ARRAYAGG(NULL)'                   => '[null,null,null]',
				'JSON_ARRAYAGG(n + 1)'                  => '[6,11,null]',
				"JSON_ARRAYAGG(CONCAT(s, ']'))"         => '["a]","b\"c]",null]',
				"JSON_ARRAYAGG('[1]')"                  => '["[1]","[1]","[1]"]',
				// Booleans.
				'JSON_ARRAYAGG(TRUE)'                   => '[true,true,true]',
				'JSON_ARRAYAGG(n > 5)'                  => '[false,true,null]',
				'JSON_ARRAYAGG((n IS NULL))'            => '[false,false,true]',
				'JSON_ARRAYAGG(NOT n > 5)'              => '[true,false,null]',
				"JSON_ARRAYAGG(s LIKE 'a' OR n = 9)"    => '[true,false,null]',
				'JSON_ARRAYAGG(id IN (1, 2))'           => '[true,true,false]',
				'JSON_ARRAYAGG(id BETWEEN 1 AND 2)'     => '[true,true,false]',
				'JSON_ARRAYAGG(EXISTS (SELECT 1))'      => '[true,true,true]',
				"JSON_ARRAYAGG(JSON_CONTAINS_PATH(j, 'one', '$.t'))" => '[true,false,null]',
				'JSON_ARRAYAGG(3 MEMBER OF(value))'     => '[true,false,null]',
				'JSON_ARRAYAGG(IF(n > 5, TRUE, FALSE))' => '[0,1,0]',
				'JSON_ARRAYAGG((n > 5) + 1)'            => '[1,2,null]',
				// JSON values.
				'JSON_ARRAYAGG(value)'                  => '[[1,2,3],{"a":1},null]',
				"JSON_ARRAYAGG(j->'$.a')"               => '[1,"x",null]',
				"JSON_ARRAYAGG(JSON_EXTRACT(j, '$.s'))" => '["5","abc",null]',
				"JSON_ARRAYAGG(j->'$.t')"               => '[true,null,null]',
				"JSON_ARRAYAGG(j->'$.o')"               => '[{"k":"v"},{},null]',
				"JSON_ARRAYAGG(CAST('[1]' AS JSON))"    => '[[1],[1],[1]]',
				"JSON_ARRAYAGG(CAST('\"a\"' AS JSON))"  => '["a","a","a"]',
				'JSON_ARRAYAGG(JSON_ARRAY(id, s))'      => '[[1,"a"],[2,"b\"c"],[3,null]]',
				"JSON_ARRAYAGG(JSON_OBJECT('s', s, 'id', id))" => '[{"s":"a","id":1},{"s":"b\"c","id":2},{"s":null,"id":3}]',
				"JSON_ARRAYAGG(JSON_KEYS(j, '$.o'))"    => '[["k"],[],null]',
				"JSON_ARRAYAGG(JSON_MERGE_PATCH(value, '{\"b\":2}'))" => '[{"b":2},{"a":1,"b":2},null]',
				'JSON_ARRAYAGG((SELECT value FROM t AS t2 WHERE t2.id = t.id))' => '[[1,2,3],{"a":1},null]',
				'JSON_ARRAYAGG((SELECT JSON_ARRAYAGG(n) FROM t AS t2 WHERE t2.id = t.id))' => '[[5],[10],[null]]',
				// Conditional expressions return JSON only when all results are JSON.
				'JSON_ARRAYAGG(IFNULL(value, JSON_ARRAY()))' => '[[1,2,3],{"a":1},[]]',
				"JSON_ARRAYAGG(COALESCE(j->'$.t', j->'$.a', NULL))" => '[true,"x",null]',
				"JSON_ARRAYAGG(IF(id = 1, j->'$.s', value))" => '["5",{"a":1},null]',
				"JSON_ARRAYAGG(CASE id WHEN 1 THEN value WHEN 2 THEN j->'$.a' ELSE JSON_ARRAY(1) END)" => '[[1,2,3],"x",[1]]',
				'JSON_ARRAYAGG(CASE WHEN id = 1 THEN value END)' => '[[1,2,3],null,null]',
				"JSON_ARRAYAGG(NULLIF(value, '1'))"     => '[[1,2,3],{"a":1},null]',
				"JSON_ARRAYAGG(IFNULL(value, '-'))"     => '["[1,2,3]","{\"a\":1}","-"]',
				'JSON_ARRAYAGG(CASE WHEN id = 1 THEN value ELSE s END)' => '["[1,2,3]","b\"c",null]',
				// JSON functions that return a string.
				"JSON_ARRAYAGG(j->>'$.o')"              => '["{\"k\":\"v\"}","{}",null]',
				"JSON_ARRAYAGG(JSON_VALUE(j, '$.o'))"   => '["{\"k\":\"v\"}","{}",null]',
				'JSON_ARRAYAGG(JSON_UNQUOTE(value))'    => '["[1,2,3]","{\"a\":1}",null]',
				'JSON_ARRAYAGG(JSON_QUOTE(s))'          => '["\"a\"","\"b\\\\\"c\"",null]',
				'JSON_ARRAYAGG(JSON_TYPE(value))'       => '["ARRAY","OBJECT",null]',
				// The result is JSON.
				"JSON_OBJECT('n', JSON_ARRAYAGG(n))"    => '{"n":[5,10,null]}',
				'JSON_LENGTH(JSON_ARRAYAGG(n))'         => '3',
				'JSON_TYPE(JSON_ARRAYAGG(n))'           => 'ARRAY',
			)
		);

		// JSON from other sources than a table.
		$queries = array(
			'SELECT JSON_ARRAYAGG(x) FROM (SELECT value AS x FROM t WHERE id < 3) q',
			'SELECT JSON_ARRAYAGG(q.value) FROM (SELECT * FROM t WHERE id < 3) q',
			'SELECT JSON_ARRAYAGG(q.x) FROM t JOIN (SELECT id, value AS x FROM t WHERE id < 3) q ON q.id = t.id',
			'WITH q AS (SELECT value AS x FROM t WHERE id < 3) SELECT JSON_ARRAYAGG(x) FROM q',
			'WITH q (y, x) AS (SELECT id, value FROM t WHERE id < 3) SELECT JSON_ARRAYAGG(x) FROM q',
			'SELECT JSON_ARRAYAGG(x) FROM (SELECT id, MAX(value) AS x FROM t WHERE id < 3 GROUP BY id) q',
		);
		foreach ( $queries as $query ) {
			$this->assertSame( '[[1,2,3],{"a":1}]', $this->driver->query( $query )->fetchColumn(), $query );
		}
		$queries = array(
			'SELECT JSON_ARRAYAGG(q.value) FROM (SELECT s AS value FROM t WHERE id < 3) q',
			'WITH q (x, value) AS (SELECT value, s FROM t WHERE id < 3) SELECT JSON_ARRAYAGG(value) FROM q',
		);
		foreach ( $queries as $query ) {
			$this->assertSame( '["a","b\"c"]', $this->driver->query( $query )->fetchColumn(), $query );
		}
	}

	public function testJsonArrayaggFunctionWithGroups(): void {
		$this->assertAggregates( array( 'JSON_ARRAYAGG(n)' => null ), 'FROM t WHERE id > 3' );
		$this->assertRowValues(
			array(
				'JSON_ARRAYAGG(id)' => array( '[1,2]', '[3]' ),
				'JSON_ARRAYAGG(n)'  => array( '[5,10]', '[null]' ),
			),
			array(
				'JSON_ARRAYAGG(id)' => 'FROM t GROUP BY id > 2 ORDER BY MIN(id)',
				'JSON_ARRAYAGG(n)'  => 'FROM t GROUP BY id > 2 ORDER BY MIN(id)',
			)
		);
		$this->assertRowValues(
			array( 'JSON_ARRAYAGG(id)' => array( '[1,2]' ) ),
			array( 'JSON_ARRAYAGG(id)' => 'FROM t GROUP BY id > 2 HAVING JSON_LENGTH(JSON_ARRAYAGG(id)) > 1' )
		);
	}

	public function testJsonArrayaggAsWindowFunction(): void {
		$this->driver->query( "UPDATE t SET s = 'b\"],[c' WHERE id = 2" );
		$this->assertRowValues(
			array(
				'JSON_ARRAYAGG(n) OVER ()'            => array( '[5,10,null]', '[5,10,null]', '[5,10,null]' ),
				'JSON_ARRAYAGG(n) OVER (ORDER BY id)' => array( '[5]', '[5,10]', '[5,10,null]' ),
				'JSON_ARRAYAGG(n) OVER (PARTITION BY id > 2 ORDER BY id DESC)' => array( '[10,5]', '[10]', '[null]' ),
				'JSON_ARRAYAGG(s) OVER (ORDER BY id ROWS BETWEEN 1 PRECEDING AND CURRENT ROW)' => array( '["a"]', '["a","b\"],[c"]', '["b\"],[c",null]' ),
				'JSON_ARRAYAGG(value) OVER (ORDER BY id ROWS 1 PRECEDING)' => array( '[[1,2,3]]', '[[1,2,3],{"a":1}]', '[{"a":1},null]' ),
				// The window has no rows.
				'JSON_ARRAYAGG(n) OVER (ORDER BY id ROWS BETWEEN 1 PRECEDING AND 1 PRECEDING)' => array( null, '[5]', '[10]' ),
				'JSON_ARRAYAGG(n) OVER w'             => array( '[5]', '[5,10]', '[5,10,null]' ),
			),
			array( 'JSON_ARRAYAGG(n) OVER w' => 'FROM t WINDOW w AS (ORDER BY id) ORDER BY id' )
		);
	}

	public function testJsonArrayaggWithOtherWindowFunctions(): void {
		// See: https://sqlite.org/src/info/9430ead7ba433cbf
		$tests = array(
			'SELECT JSON_ARRAYAGG(id) OVER (), COUNT(*) OVER () FROM t' => array(
				array( '[1,2,3]', '3' ),
				array( '[1,2,3]', '3' ),
				array( '[1,2,3]', '3' ),
			),
			'SELECT JSON_ARRAYAGG(id) OVER (ORDER BY id), MAX(n) OVER (ORDER BY id), JSON_ARRAYAGG(value) OVER (ORDER BY id) FROM t ORDER BY id' => array(
				array( '[1]', '5', '[[1,2,3]]' ),
				array( '[1,2]', '10', '[[1,2,3],{"a":1}]' ),
				array( '[1,2,3]', '10', '[[1,2,3],{"a":1},null]' ),
			),
			'SELECT JSON_ARRAYAGG(id) OVER (PARTITION BY id > 1), COUNT(*) OVER (PARTITION BY id > 1), JSON_ARRAYAGG(n) OVER (PARTITION BY id > 1) FROM t ORDER BY id' => array(
				array( '[1]', '1', '[5]' ),
				array( '[2,3]', '2', '[10,null]' ),
				array( '[2,3]', '2', '[10,null]' ),
			),
			'SELECT JSON_ARRAYAGG(id) OVER w, SUM(id) OVER w, JSON_ARRAY(JSON_ARRAYAGG(s) OVER w) FROM t WINDOW w AS (ORDER BY id ROWS 1 PRECEDING) ORDER BY id' => array(
				array( '[1]', '1', '[["a"]]' ),
				array( '[1,2]', '3', '[["a","b\"c"]]' ),
				array( '[2,3]', '5', '[["b\"c",null]]' ),
			),
		);
		foreach ( $tests as $query => $expected ) {
			$this->assertSame( $expected, $this->driver->query( $query )->fetchAll( PDO::FETCH_NUM ), $query );
		}
	}

	public function testJsonObjectAndJsonArrayFunctions(): void {
		$this->assertValues(
			array(
				'JSON_ARRAY()'                          => '[]',
				"JSON_ARRAY(1, 1.5, 'a', NULL, '[1]')"  => '[1,1.5,"a",null,"[1]"]',
				'JSON_ARRAY(TRUE, FALSE, 1 = 1, NOT 1)' => '[true,false,true,false]',
				"JSON_ARRAY('a' REGEXP 'A', REGEXP_LIKE('a', 'b'), ISNULL(NULL), NULL = 1, NULL IS NOT TRUE, 1 AND 0)" => '[true,false,true,null,true,false]',
				'JSON_OBJECT()'                         => '{}',
				'JSON_OBJECT(5, 1)'                     => '{"5":1}',
				"JSON_OBJECT('a', 1, 'b', JSON_ARRAY(TRUE))" => '{"a":1,"b":[true]}',
				"JSON_OBJECT(CONCAT('a', 'b'), 1 > 2)"  => '{"ab":false}',
				"JSON_OBJECT('a', (SELECT JSON_ARRAYAGG(n) FROM t))" => '{"a":[5,10,null]}',
				"JSON_OBJECT('a', COALESCE((SELECT JSON_ARRAYAGG(n) FROM t WHERE id > 3), JSON_ARRAY()))" => '{"a":[]}',
				"JSON_ARRAY((SELECT JSON_OBJECT('a', JSON_ARRAY(1))))" => '[{"a":[1]}]',
			)
		);
		$this->assertRowValues(
			array(
				'JSON_ARRAY(id, n, s)'              => array( '[1,5,"a"]', '[2,10,"b\"c"]', '[3,null,null]' ),
				"JSON_OBJECT('v', value, 'id', id)" => array( '{"v":[1,2,3],"id":1}', '{"v":{"a":1},"id":2}', '{"v":null,"id":3}' ),
				"JSON_OBJECT('o', j->>'$.o', 't', j->'$.t')" => array( '{"o":"{\"k\":\"v\"}","t":true}', '{"o":"{}","t":null}', '{"o":null,"t":null}' ),
			)
		);
		$this->assertAggregates(
			array(
				"JSON_ARRAYAGG(JSON_OBJECT('v', value, 'id', id))" => '[{"v":[1,2,3],"id":1},{"v":{"a":1},"id":2},{"v":null,"id":3}]',
				"JSON_OBJECT('ids', JSON_ARRAYAGG(id), 'count', COUNT(*))" => '{"ids":[1,2,3],"count":3}',
			)
		);

		$this->driver->query( "UPDATE t SET value = JSON_OBJECT('old', value) WHERE id = 1" );
		$this->driver->query( "INSERT INTO t (id, value) VALUES (4, JSON_ARRAY(TRUE)), (5, JSON_OBJECT('a', 1))" );
		$this->driver->query( 'INSERT INTO t (id, value) VALUES (5, NULL) ON DUPLICATE KEY UPDATE value = JSON_ARRAY(value)' );
		$this->assertRowValues( array( 'value' => array( '{"old":[1,2,3]}', '{"a":1}', null, '[true]', '[{"a":1}]' ) ) );
	}

	public function testJsonModificationFunctions(): void {
		$this->assertValues(
			array(
				"JSON_SET('{\"a\":1}', '$.a', TRUE, '$.b', NULL, '$.c', 1.5, '$.d', '[1]')" => '{"a":true,"b":null,"c":1.5,"d":"[1]"}',
				"JSON_SET('{}', '$.a', JSON_ARRAY(1), '$.b', (SELECT JSON_ARRAYAGG(id) FROM t))" => '{"a":[1],"b":[1,2,3]}',
				"JSON_INSERT('{\"a\":1}', '$.a', 2, '$.b', 1 = 2)" => '{"a":1,"b":false}',
				"JSON_REPLACE('{\"a\":1}', '$.a', 1 = 1, '$.b', 2)" => '{"a":true}',
				"JSON_SET('[1,2]', '$ [ 1 ]', FALSE)"  => '[1,false]',
				"JSON_SET(JSON_SET('{}', '$.a', TRUE), '$.b', FALSE)" => '{"a":true,"b":false}',
				"JSON_SET(NULL, '$.a', 1)"             => null,
				"JSON_ARRAY(JSON_SET('{}', '$.a', 1))" => '[{"a":1}]',
			)
		);
		$this->assertRowValues(
			array(
				"JSON_SET(j->'$.o', '$.k', value)" => array( '{"k":[1,2,3]}', '{"k":{"a":1}}', null ),
				"JSON_SET('{}', '$.a', JSON_EXTRACT(j, '$.t'), '$.b', j->'$.a')" => array( '{"a":true,"b":1}', '{"a":null,"b":"x"}', '{"a":null,"b":null}' ),
			)
		);

		$this->driver->query( "UPDATE t SET value = JSON_SET(value, '$.t', TRUE, '$.j', j->'$.o') WHERE id = 2" );
		$this->assertRowValues( array( 'value' => array( '[1,2,3]', '{"a":1,"t":true,"j":{}}', null ) ) );
	}

	public function testJsonFunctionsWithColumnAliases(): void {
		$queries = array(
			'SELECT id, value AS v FROM t HAVING JSON_LENGTH(v) = 3',
			"SELECT id, value AS v FROM t HAVING JSON_TYPE(v) = 'ARRAY'",
			'SELECT id, value AS v FROM t HAVING 3 MEMBER OF(v)',
			'SELECT id, value AS v FROM t ORDER BY JSON_LENGTH(v) DESC LIMIT 1',
			'SELECT MIN(id), JSON_LENGTH(value) AS length FROM t GROUP BY length HAVING length = 3',
			'SELECT a.id FROM t AS a JOIN t AS b ON JSON_LENGTH(a.value) = 3 AND a.id = b.id',
			'SELECT a.id FROM t AS a LEFT JOIN t AS b ON b.id MEMBER OF(a.value) WHERE b.id = 3',
		);
		foreach ( $queries as $query ) {
			$this->assertSame( array( '1' ), $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	public function testJsonFunctionsInDataManipulation(): void {
		$this->driver->query( 'UPDATE t SET n = JSON_LENGTH(value), s = JSON_TYPE(value)' );
		$this->assertRowValues(
			array(
				'n' => array( '3', '1', null ),
				's' => array( 'ARRAY', 'OBJECT', null ),
			)
		);

		$this->driver->query( "INSERT INTO t (id, n, value) VALUES (4, JSON_LENGTH('[1,2]'), JSON_KEYS('{\"a\":1}'))" );
		$this->driver->query( "INSERT INTO t (id, value) VALUES (4, '[1,2,3,4]') ON DUPLICATE KEY UPDATE n = JSON_LENGTH(value) + JSON_LENGTH(VALUES(value))" );
		$this->driver->query( 'INSERT INTO t (id, n, value) SELECT id + 4, JSON_LENGTH(value), JSON_ARRAY(value) FROM t WHERE id = 1' );
		$this->assertRowValues(
			array(
				'n'     => array( '3', '1', null, '5', '3' ),
				'value' => array( '[1,2,3]', '{"a":1}', null, '["a"]', '[[1,2,3]]' ),
			)
		);

		$this->driver->query( 'DELETE FROM t WHERE JSON_LENGTH(value) = 1 OR 3 MEMBER OF(value)' );
		$this->assertRowValues( array( 'id' => array( '3' ) ) );
	}

	public function testColumnNames(): void {
		$expressions = array(
			"j->>'$.a'",
			"j ->> '$.a'",
			"JSON_UNQUOTE( j->'$.a' )",
			"JSON_VALUE(j, '$.a')",
			'1 MEMBER OF(value)',
			'JSON_ARRAYAGG(value)',
		);
		foreach ( $expressions as $expression ) {
			$row = $this->driver->query( "SELECT $expression FROM t" )->fetch( PDO::FETCH_ASSOC );
			$this->assertSame( array( $expression ), array_keys( $row ) );
		}
	}

	public function testInvalidJson(): void {
		$expressions = array(
			"JSON_UNQUOTE('\"a\" b \"c\"')",
			"JSON_UNQUOTE(JSON_EXTRACT('abc', '$.a'))",
			"JSON_TYPE('abc')",
			"JSON_TYPE('')",
			"JSON_LENGTH('abc')",
			"JSON_CONTAINS_PATH('abc', 'one', '$.a')",
			"JSON_MERGE_PATCH('{}', 'abc')",
			"1 MEMBER OF('abc')",
			"JSON_KEYS('')",
		);
		foreach ( $expressions as $expression ) {
			$this->assertQueryError( "SELECT $expression", 'SQLSTATE[HY000]: General error: 1 malformed JSON' );
		}
	}

	public function testUnsupportedForms(): void {
		$errors = array(
			"1 MEMBER OF(j->'$.*')"                        => "JSON path: '$.*'",
			"COUNT(*) MEMBER OF('[1]')"                    => 'MEMBER OF with an aggregate or window function in its arguments',
			'1 MEMBER OF(MAX(value))'                      => 'MEMBER OF with an aggregate or window function in its arguments',
			"JSON_LENGTH(j, '$.*')"                        => "JSON path: '$.*'",
			"JSON_KEYS(j, '$.*')"                          => "JSON path: '$.*'",
			"JSON_CONTAINS_PATH(j, 'one', '$.*')"          => "JSON path: '$.*'",
			"JSON_CONTAINS_PATH(j, 'both', '$.a')"         => "JSON_CONTAINS_PATH() with a second argument other than 'one' or 'all'",
			"JSON_CONTAINS_PATH(j, s, '$.a')"              => "JSON_CONTAINS_PATH() with a second argument other than 'one' or 'all'",
			'JSON_LENGTH(MAX(value))'                      => 'JSON_LENGTH() with an aggregate or window function in its arguments',
			"JSON_LENGTH(JSON_ARRAY(COUNT(*)), '$[0]')"    => 'JSON_LENGTH() with an aggregate or window function in its arguments',
			'JSON_LENGTH(FIRST_VALUE(value) OVER ())'      => 'JSON_LENGTH() with an aggregate or window function in its arguments',
			"JSON_KEYS(value, CONCAT('$[', MAX(id), ']'))" => 'JSON_KEYS() with an aggregate or window function in its arguments',
			"JSON_SET(j, '$.*', 1)"                        => "JSON path: '$.*'",
		);
		foreach ( array( 'RETURNING SIGNED', 'NULL ON EMPTY', "DEFAULT 'a' ON ERROR", 'RETURNING CHAR ERROR ON EMPTY ERROR ON ERROR' ) as $clause ) {
			$errors[ "JSON_VALUE(j, '$.a' $clause)" ] = 'JSON_VALUE() with RETURNING, ON EMPTY, or ON ERROR';
		}
		foreach ( $errors as $expression => $cause ) {
			$this->assertQueryError( "SELECT $expression FROM t", "MySQL query not supported. Cause: $cause" );
		}
	}

	public function testIncorrectArgumentCount(): void {
		$expressions = array(
			'JSON_UNQUOTE()'                  => 'JSON_UNQUOTE',
			"json_unquote('a', 'b')"          => 'json_unquote',
			"JSON_TYPE('1', '$')"             => 'JSON_TYPE',
			'JSON_QUOTE()'                    => 'JSON_QUOTE',
			"JSON_LENGTH('[]', '$', '$')"     => 'JSON_LENGTH',
			'JSON_KEYS()'                     => 'JSON_KEYS',
			"JSON_MERGE_PATCH('{}')"          => 'JSON_MERGE_PATCH',
			"JSON_CONTAINS_PATH('{}', 'one')" => 'JSON_CONTAINS_PATH',
			"JSON_SET('{}', '$.a')"           => 'JSON_SET',
		);
		foreach ( $expressions as $expression => $name ) {
			$driver_message = "Incorrect parameter count in the call to native function '$name'";
			$exception      = $this->assertQueryError(
				"SELECT $expression",
				'SQLSTATE[42000]: Syntax error or access violation: 1582 ' . $driver_message
			);
			$this->assertSame( '42000', $exception->getCode() );
			$this->assertSame( array( '42000', 1582, $driver_message ), $exception->errorInfo );
		}
	}

	/**
	 * Assert values of expressions that don't use a table.
	 *
	 * @param array<string, string|null> $tests The expected values by expression.
	 */
	private function assertValues( array $tests ): void {
		foreach ( $tests as $expression => $expected ) {
			$this->assertSame( $expected, $this->driver->query( "SELECT $expression" )->fetchColumn(), $expression );
		}
	}

	/**
	 * Assert values of expressions in all rows of the table.
	 *
	 * @param array<string, array<string|null>> $tests The expected values by expression.
	 * @param array<string, string>             $from  Custom FROM clauses by expression.
	 */
	private function assertRowValues( array $tests, array $from = array() ): void {
		foreach ( $tests as $expression => $expected ) {
			$query = "SELECT $expression " . ( $from[ $expression ] ?? 'FROM t ORDER BY id' );
			$this->assertSame( $expected, $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	/**
	 * Assert values of expressions with an aggregate function.
	 *
	 * @param array<string, string|null> $tests The expected values by expression.
	 * @param string                     $from  Optional. The FROM clause.
	 */
	private function assertAggregates( array $tests, string $from = 'FROM t' ): void {
		foreach ( $tests as $expression => $expected ) {
			$query = "SELECT $expression $from";
			$this->assertSame( array( $expected ), $this->driver->query( $query )->fetchAll( PDO::FETCH_COLUMN ), $query );
		}
	}

	/**
	 * Assert which rows of the table match a condition.
	 *
	 * @param array<string, int[]> $tests The expected row IDs by condition.
	 */
	private function assertMatchingIds( array $tests ): void {
		foreach ( $tests as $condition => $expected ) {
			$ids = $this->driver->query( "SELECT id FROM t WHERE $condition ORDER BY id" )->fetchAll( PDO::FETCH_COLUMN );
			$this->assertSame( $expected, array_map( 'intval', $ids ), $condition );
		}
	}

	/**
	 * Get the plan of the SQLite query that a MySQL query is translated to.
	 *
	 * @param  string $query The MySQL query.
	 * @return string        The steps of the plan.
	 */
	private function get_query_plan( string $query ): string {
		$this->driver->query( $query );
		$queries = $this->driver->get_last_sqlite_queries();
		$plan    = $this->driver->get_connection()->query( 'EXPLAIN QUERY PLAN ' . end( $queries )['sql'] );
		return implode( "\n", array_column( $plan->fetchAll( PDO::FETCH_ASSOC ), 'detail' ) );
	}

	private function assertQueryError( string $query, string $message ): WP_MySQL_On_SQLite_Exception {
		$exception = null;
		try {
			$this->driver->query( $query );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception, "An exception was expected: $query" );
		$this->assertSame( $message, $exception->getMessage(), $query );
		return $exception;
	}
}
