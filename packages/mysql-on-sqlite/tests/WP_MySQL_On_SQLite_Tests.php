<?php

use PHPUnit\Framework\TestCase;

class WP_MySQL_On_SQLite_Tests extends TestCase {
	/**
	 * SQL mode bit values asserted independently from the driver implementation.
	 */
	private const SQL_MODE_REAL_AS_FLOAT            = 1 << 0;
	private const SQL_MODE_PIPES_AS_CONCAT          = 1 << 1;
	private const SQL_MODE_ANSI_QUOTES              = 1 << 2;
	private const SQL_MODE_NOT_USED                 = 1 << 4;
	private const SQL_MODE_POSTGRESQL               = 1 << 8;
	private const SQL_MODE_ORACLE                   = 1 << 9;
	private const SQL_MODE_ANSI                     = 1 << 18;
	private const SQL_MODE_NO_BACKSLASH_ESCAPES     = 1 << 20;
	private const SQL_MODE_TRADITIONAL              = 1 << 27;
	private const SQL_MODE_TIME_TRUNCATE_FRACTIONAL = 1 << 32;
	private const UNKNOWN_SQL_MODE_BIT              = 1 << 33;

	private const SAVEPOINT_DOES_NOT_EXIST_ERROR = 'SQLSTATE[42000]: Syntax error or access violation: 1305 SAVEPOINT %s does not exist';

	/** @var WP_MySQL_On_SQLite */
	private $engine;

	/** @var PDO */
	private $sqlite;

	/** @var mixed */
	private $last_result;

	/** @var WP_MySQL_On_SQLite_Statement */
	private $last_statement;

	// Before each test, we create a new database
	public function setUp(): void {
		$pdo_class    = PHP_VERSION_ID >= 80400 ? Pdo\Sqlite::class : PDO::class;
		$this->sqlite = new $pdo_class( 'sqlite::memory:' );

		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array( 'sqlite_pdo' => $this->sqlite )
		);
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		$this->query(
			"CREATE TABLE _options (
					ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name TEXT NOT NULL default '',
					option_value TEXT NOT NULL default ''
				);"
		);
		$this->query(
			"CREATE TABLE _dates (
					ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name TEXT NOT NULL default '',
					option_value DATETIME NOT NULL
				);"
		);
	}

	private function assertQuery( $sql ) {
		$retval = $this->query( $sql );
		$this->assertNotFalse( $retval );
		return $retval;
	}

	private function assertQueryError( $sql, $error_message ): WP_MySQL_On_SQLite_Exception {
		$exception = null;
		try {
			$this->query( $sql );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception, 'An exception was expected, but none was thrown.' );
		$this->assertSame( $error_message, $exception->getMessage() );
		return $exception;
	}

	private function query( $sql ) {
		$statement            = $this->engine->query( $sql, PDO::FETCH_OBJ );
		$this->last_statement = $statement;
		if ( $statement->columnCount() > 0 ) {
			$this->last_result = $statement->fetchAll();
		} else {
			$this->last_result = $statement->rowCount();
		}
		return $this->last_result;
	}

	private function getLastColumnMeta(): array {
		$column_meta  = array();
		$column_count = $this->last_statement->columnCount();
		for ( $i = 0; $i < $column_count; $i++ ) {
			$column_meta[] = $this->last_statement->getColumnMeta( $i );
		}
		return $column_meta;
	}

	/**
	 * Reconnect as if the database was configured by an older driver version,
	 * so that the new connection configures the database again.
	 */
	private function reconnectAfterDriverUpgrade(): void {
		$this->sqlite->exec(
			sprintf(
				"UPDATE %s SET value = '0.0.0' WHERE name = '%s'",
				WP_MySQL_On_SQLite::GLOBAL_VARIABLES_TABLE_NAME,
				WP_MySQL_On_SQLite::DRIVER_VERSION_VARIABLE_NAME
			)
		);

		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array( 'sqlite_pdo' => $this->sqlite )
		);
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
	}

	/**
	 * Fetch a timestamp column, replacing values set by the tested updates with $now.
	 *
	 * Values between $now and the time of this call are replaced, so a timestamp
	 * that is too old or in the future still fails the assertion.
	 *
	 * @param  string $query A query that selects a single timestamp column.
	 * @param  string $now   The time before the tested updates, in UTC.
	 * @return array         The column values.
	 */
	private function getOnUpdateTimestamps( string $query, string $now ): array {
		$after = gmdate( 'Y-m-d H:i:s' );
		return array_map(
			function ( $row ) use ( $now, $after ) {
				$value = current( (array) $row );
				return null !== $value && $value >= $now && $value <= $after ? $now : $value;
			},
			$this->assertQuery( $query )
		);
	}

	/**
	 * Create an ON UPDATE CURRENT_TIMESTAMP trigger, as driver versions <= 3.1.1 did.
	 *
	 * @param string $table  The table name.
	 * @param string $column The column name.
	 * @param bool   $legacy Whether to use the legacy driver's trigger name.
	 */
	private function createOnUpdateTrigger( string $table, string $column, bool $legacy = false ): void {
		$connection   = $this->engine->get_connection();
		$trigger_name = $legacy ? "__{$table}_{$column}_on_update__" : "_wp_sqlite_{$table}_{$column}_on_update";
		$this->sqlite->exec(
			sprintf(
				'CREATE TRIGGER %1$s
				AFTER UPDATE ON %2$s
				FOR EACH ROW
				BEGIN
					UPDATE %2$s SET %3$s = CURRENT_TIMESTAMP WHERE rowid = NEW.rowid;
				END',
				$connection->quote_identifier( $trigger_name ),
				$connection->quote_identifier( $table ),
				$connection->quote_identifier( $column )
			)
		);
	}

	/**
	 * Create tables with binary column defaults, as driver versions <= 3.1.2 did.
	 *
	 * These versions stored BINARY and VARBINARY defaults as written, and they used
	 * them and the expression defaults of binary columns as TEXT defaults in SQLite.
	 */
	private function createBinaryDefaultTablesFromOlderVersion(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				id INT PRIMARY KEY,
				hex_string BINARY(2) NOT NULL DEFAULT x'0000',
				hex_number VARBINARY(4) NOT NULL DEFAULT 0xDEADBEEF,
				bit_string VARBINARY(4) NOT NULL DEFAULT b'01000001',
				plain_text VARBINARY(4) NOT NULL DEFAULT 'abcd',
				empty_text VARBINARY(4) NOT NULL DEFAULT '',
				expression BLOB DEFAULT ('abc')
			)"
		);
		$this->assertQuery( "CREATE TABLE t_expression (id INT PRIMARY KEY, expression BLOB DEFAULT ('abc'))" );

		$statement = $this->sqlite->prepare(
			"UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = ? WHERE table_name = 't' AND column_name = ?"
		);
		$statement->execute( array( "x'0000'", 'hex_string' ) );
		$statement->execute( array( '0xdeadbeef', 'hex_number' ) );
		$statement->execute( array( "b'01000001'", 'bit_string' ) );
		$statement->execute( array( 'abcd', 'plain_text' ) );

		$is_legacy_sqlite = version_compare( $this->engine->get_sqlite_version(), WP_MySQL_On_SQLite::MINIMUM_SQLITE_VERSION, '<' );
		$strict           = $is_legacy_sqlite ? '' : ' STRICT';

		$this->sqlite->exec( 'DROP TABLE t' );
		$this->sqlite->exec(
			"CREATE TABLE `t` (
				`id` INT NOT NULL,
				`hex_string` BLOB NOT NULL DEFAULT 'x''0000''',
				`hex_number` BLOB NOT NULL DEFAULT '0xdeadbeef',
				`bit_string` BLOB NOT NULL DEFAULT 'b''01000001''',
				`plain_text` BLOB NOT NULL DEFAULT 'abcd',
				`empty_text` BLOB NOT NULL DEFAULT '',
				`expression` BLOB DEFAULT ('abc'),
				PRIMARY KEY (`id`)
			)$strict"
		);
		$this->sqlite->exec( 'DROP TABLE t_expression' );
		$this->sqlite->exec( "CREATE TABLE `t_expression` (`id` INT NOT NULL, `expression` BLOB DEFAULT ('abc'), PRIMARY KEY (`id`))$strict" );
	}

	public function testRegexp() {
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('rss_0123456789abcdef0123456789abcdef', '1');"
		);
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('transient', '1');"
		);

		$this->assertQuery( "DELETE FROM _options WHERE option_name  REGEXP '^rss_.+$'" );
		$this->assertQuery( 'SELECT * FROM _options' );
		$this->assertCount( 1, $this->last_result );
	}

	/**
	 * @dataProvider regexpOperators
	 */
	public function testRegexps( $operator, $regexp, $expected_result ) {
		$this->assertQuery(
			"INSERT INTO _options (option_name) VALUES ('rss_123'), ('RSS_123'), ('transient');"
		);

		$this->assertQuery( "SELECT ID, option_name FROM _options WHERE option_name $operator '$regexp' ORDER BY id LIMIT 1" );
		$this->assertEquals(
			array( $expected_result ),
			$this->last_result
		);
	}

	public static function regexpOperators() {
		$lowercase_rss       = (object) array(
			'ID'          => '1',
			'option_name' => 'rss_123',
		);
		$uppercase_rss       = (object) array(
			'ID'          => '2',
			'option_name' => 'RSS_123',
		);
		$lowercase_transient = (object) array(
			'ID'          => '3',
			'option_name' => 'transient',
		);
		return array(
			array( 'REGEXP', '^RSS_.+$', $lowercase_rss ),
			array( 'RLIKE', '^RSS_.+$', $lowercase_rss ),
			array( 'REGEXP BINARY', '^RSS_.+$', $uppercase_rss ),
			array( 'RLIKE BINARY', '^RSS_.+$', $uppercase_rss ),
			array( 'NOT REGEXP', '^RSS_.+$', $lowercase_transient ),
			array( 'NOT RLIKE', '^RSS_.+$', $lowercase_transient ),
			array( 'NOT REGEXP BINARY', '^RSS_.+$', $lowercase_rss ),
			array( 'NOT RLIKE BINARY', '^RSS_.+$', $lowercase_rss ),
		);
	}

	public function testRegexpFunctionsWithTableColumns() {
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES
				('test-ignore', 'unchanged'),
				('test-remove', 'unchanged'),
				('keep', 'unchanged');"
		);

		$this->assertQuery(
			"SELECT
				option_name,
				REGEXP_REPLACE(option_name, '(-ignore|-remove)\$', '') AS replacement_result,
				REGEXP_SUBSTR(option_name, '[^-]+\$') AS substring_result,
				REGEXP_INSTR(option_name, '-') AS position_result
			FROM _options
			WHERE REGEXP_LIKE(option_name, '^test-')
			ORDER BY option_name"
		);
		$this->assertEquals(
			array(
				(object) array(
					'option_name'        => 'test-ignore',
					'replacement_result' => 'test',
					'substring_result'   => 'ignore',
					'position_result'    => '5',
				),
				(object) array(
					'option_name'        => 'test-remove',
					'replacement_result' => 'test',
					'substring_result'   => 'remove',
					'position_result'    => '5',
				),
			),
			$this->last_result
		);

		$this->assertQuery(
			"UPDATE _options
			SET option_value = REGEXP_REPLACE(option_name, '^test-', '')
			WHERE REGEXP_LIKE(option_name, '^test-')"
		);
		$this->assertQuery( "SELECT option_name, option_value FROM _options WHERE option_value != 'unchanged' ORDER BY option_name" );
		$this->assertEquals(
			array(
				(object) array(
					'option_name'  => 'test-ignore',
					'option_value' => 'ignore',
				),
				(object) array(
					'option_name'  => 'test-remove',
					'option_value' => 'remove',
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider regexpLikeQueries
	 */
	public function testRegexpLike( $query, $expected_result ) {
		$this->assertQuery( $query );
		$this->assertSame( $expected_result, $this->last_result[0]->result );
	}

	public static function regexpLikeQueries() {
		return array(
			'no match type'                    => array( "SELECT REGEXP_LIKE('ABC', 'b') AS result", '1' ),
			'empty match type'                 => array( "SELECT REGEXP_LIKE('ABC', 'b', '') AS result", '1' ),
			'case-sensitive'                   => array( "SELECT REGEXP_LIKE('ABC', 'b', 'c') AS result", '0' ),
			'case-insensitive'                 => array( "SELECT REGEXP_LIKE('ABC', 'b', 'i') AS result", '1' ),
			'last "i" wins'                    => array( "SELECT REGEXP_LIKE('ABC', 'b', 'ci') AS result", '1' ),
			'last "c" wins'                    => array( "SELECT REGEXP_LIKE('ABC', 'b', 'ic') AS result", '0' ),
			'single line'                      => array( "SELECT REGEXP_LIKE('a\\nb', '^b') AS result", '0' ),
			'multiline'                        => array( "SELECT REGEXP_LIKE('a\\nb', '^b', 'm') AS result", '1' ),
			'dot without line break'           => array( "SELECT REGEXP_LIKE('a\\nb', 'a.b') AS result", '0' ),
			'dot with line break'              => array( "SELECT REGEXP_LIKE('a\\nb', 'a.b', 'n') AS result", '1' ),
			'Unix line breaks'                 => array( "SELECT REGEXP_LIKE('a\\nb', '^b', 'mu') AS result", '1' ),
			'repeated letters'                 => array( "SELECT REGEXP_LIKE('a\\nb', '^b', 'mm') AS result", '1' ),
			'NULL subject'                     => array( "SELECT REGEXP_LIKE(NULL, 'b') AS result", null ),
			'NULL pattern'                     => array( "SELECT REGEXP_LIKE('ABC', NULL) AS result", null ),
			'NULL match type'                  => array( "SELECT REGEXP_LIKE('ABC', 'b', NULL) AS result", null ),
			'NULL match type, invalid pattern' => array( "SELECT REGEXP_LIKE('ABC', '(b', NULL) AS result", null ),
			'NULL REGEXP subject'              => array( "SELECT NULL REGEXP 'b' AS result", null ),
			'NULL REGEXP pattern'              => array( "SELECT 'ABC' REGEXP NULL AS result", null ),
			'NULL NOT REGEXP'                  => array( "SELECT NULL NOT REGEXP 'b' AS result", null ),
		);
	}

	/**
	 * @dataProvider regexpLikeInvalidMatchTypeQueries
	 */
	public function testRegexpLikeWithInvalidMatchType( $query ) {
		$this->assertQueryError( $query, 'Incorrect arguments to regexp_like' );
	}

	public static function regexpLikeInvalidMatchTypeQueries() {
		return array(
			'subject and pattern' => array( "SELECT REGEXP_LIKE('ABC', 'b', 'x')" ),
			'NULL subject'        => array( "SELECT REGEXP_LIKE(NULL, 'b', 'x')" ),
			'NULL pattern'        => array( "SELECT REGEXP_LIKE('ABC', NULL, 'x')" ),
			'number'              => array( "SELECT REGEXP_LIKE('ABC', 'b', 1)" ),
		);
	}

	/**
	 * @dataProvider regexpLikeErrors
	 */
	public function testRegexpLikeErrors( $sql, $message ) {
		$this->assertQueryError( "SELECT $sql", $message );
	}

	public static function regexpLikeErrors() {
		return array(
			'invalid pattern' => array( "REGEXP_LIKE('abc', '(abc')", 'Invalid regular expression: (abc.' ),
			'unknown escape'  => array( "REGEXP_LIKE('y', '\\\\y')", 'Invalid regular expression: \\y.' ),
			'ICU escape'      => array( "REGEXP_LIKE('A', '\\\\u0041')", 'Invalid regular expression: \\u0041.' ),
			'bad property'    => array( "REGEXP_LIKE('a', '\\\\p{Foo}')", 'Invalid regular expression: \\p{Foo}.' ),
			'operator escape' => array( "'y' REGEXP '\\\\y'", 'Invalid regular expression: \\y.' ),
			'binary escape'   => array( "X'FF' REGEXP '\\\\y'", 'Invalid regular expression: \\y.' ),
			'extra argument'  => array(
				"REGEXP_LIKE('abc', 'abc', 'c', 'extra')",
				'SQLSTATE[HY000]: General error: 1 wrong number of arguments to function REGEXP_LIKE()',
			),
		);
	}

	/**
	 * @dataProvider regexpMatchTypeFlagCases
	 */
	public function testRegexpMatchTypeMultipleFlags( $match_type, $expected ) {
		// "^a.b$" matches the last two lines only when case is ignored, "^" matches after
		// a line break ("m"), and "." matches a line break ("n").
		$this->assertQuery( "SELECT REGEXP_LIKE('X\\nA\\nB', '^a.b\$', '$match_type') AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpMatchTypeFlagCases() {
		return array(
			'"i" after "c"' => array( 'cimn', '1' ),
			'"c" after "i"' => array( 'imnc', '0' ),
			'no "m"'        => array( 'cin', '0' ),
			'no "n"'        => array( 'cim', '0' ),
		);
	}

	/**
	 * @dataProvider regexpBinaryDataCases
	 */
	public function testRegexpFunctionsMatchBinaryDataByBytes( $value, $sql, $expected ) {
		// Like the REGEXP operator, the functions match data that is not valid UTF-8 byte
		// by byte, and case-sensitively, unless the match type says otherwise. Positions
		// count bytes then, like in MySQL binary strings.
		$this->assertQuery( 'CREATE TABLE blobs (b BLOB)' );
		$this->assertQuery( "INSERT INTO blobs VALUES ($value)" );
		$this->assertQuery( "SELECT $sql AS r FROM blobs" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpBinaryDataCases() {
		return array(
			'any byte'                         => array( "X'61FF62'", "REGEXP_LIKE(b, 'a.b')", '1' ),
			'other case'                       => array( "X'61FF62'", "REGEXP_LIKE(b, 'A.B')", '0' ),
			'ignore case'                      => array( "X'61FF62'", "REGEXP_LIKE(b, 'A.B', 'i')", '1' ),
			'match case'                       => array( "X'61FF62'", "REGEXP_LIKE(b, 'a.b', 'c')", '1' ),
			'0x85 in a character'              => array( "X'78C485FF79'", "REGEXP_LIKE(b, 'x.*y')", '1' ),
			'CR'                               => array( "X'610D62FF'", "REGEXP_LIKE(b, 'a.b')", '0' ),
			'CR, Unix line break'              => array( "X'610D62FF'", "REGEXP_LIKE(b, 'a.b', 'u')", '1' ),

			'REGEXP_REPLACE, any byte'         => array( "X'61FF62'", "REGEXP_REPLACE(b, 'a.b', 'x')", 'x' ),
			'REGEXP_REPLACE, other case'       => array( "X'61FF41'", "REGEXP_REPLACE(b, 'a', 'x')", "x\xFFA" ),
			'REGEXP_REPLACE, ignore case'      => array( "X'61FF41'", "REGEXP_REPLACE(b, 'a', 'x', 1, 0, 'i')", "x\xFFx" ),
			'REGEXP_REPLACE, pos'              => array( "X'C485FF61'", "REGEXP_REPLACE(b, '.', 'x', 3)", "\xC4\x85xx" ),
			'REGEXP_REPLACE, pos one past end' => array( "X'C485FF'", "REGEXP_REPLACE(b, '\$', 'x', 4)", "\xC4\x85\xFFx" ),
			'REGEXP_REPLACE, occurrence'       => array( "X'C485FF'", "REGEXP_REPLACE(b, '(.)', '[\$1]', 2, 1)", "\xC4[\x85]\xFF" ),
			'REGEXP_REPLACE, empty matches'    => array( "X'C485FF'", "REGEXP_REPLACE(b, 'x*', '-')", "-\xC4-\x85-\xFF-" ),

			'REGEXP_SUBSTR, any byte'          => array( "X'61FF62'", "REGEXP_SUBSTR(b, 'a.b')", "a\xFFb" ),
			'REGEXP_SUBSTR, other case'        => array( "X'61FF41'", "REGEXP_SUBSTR(b, 'a.a')", null ),
			'REGEXP_SUBSTR, ignore case'       => array( "X'61FF41'", "REGEXP_SUBSTR(b, 'a.a', 1, 1, 'i')", "a\xFFA" ),
			'REGEXP_SUBSTR, pos'               => array( "X'C485FF61'", "REGEXP_SUBSTR(b, '.', 2)", "\x85" ),
			'REGEXP_SUBSTR, pos one past end'  => array( "X'C485FF'", "REGEXP_SUBSTR(b, 'x*', 4)", '' ),
			'REGEXP_SUBSTR, occurrence'        => array( "X'C485FF'", "REGEXP_SUBSTR(b, '.', 1, 3)", "\xFF" ),
			'REGEXP_SUBSTR, empty matches'     => array( "X'C485FF'", "REGEXP_SUBSTR(b, 'x*', 1, 4)", '' ),

			'REGEXP_INSTR, other case'         => array( "X'61FF41'", "REGEXP_INSTR(b, 'A')", '3' ),
			'REGEXP_INSTR, ignore case'        => array( "X'61FF41'", "REGEXP_INSTR(b, 'A', 1, 1, 0, 'i')", '1' ),
			'REGEXP_INSTR, position'           => array( "X'C485FF61'", "REGEXP_INSTR(b, 'a')", '4' ),
			'REGEXP_INSTR, end position'       => array( "X'C485FF61'", "REGEXP_INSTR(b, '.\$', 1, 1, 1)", '5' ),
			'REGEXP_INSTR, pos'                => array( "X'C485FF61'", "REGEXP_INSTR(b, '^.', 2)", '2' ),
			'REGEXP_INSTR, occurrence'         => array( "X'C485FF'", "REGEXP_INSTR(b, '.', 1, 3)", '3' ),
			'REGEXP_INSTR, empty matches'      => array( "X'C485FF'", "REGEXP_INSTR(b, 'x*', 1, 3)", '3' ),
		);
	}

	public function testRegexpBacktrackLimit() {
		// Classic exponential-backtracking pattern that exceeds PCRE's default
		// backtrack limit; exercises the PREG_BACKTRACK_LIMIT_ERROR branch of
		// regexp_fail().
		$subject = str_repeat( 'a', 30 );
		$this->assertQueryError(
			"SELECT REGEXP_LIKE('$subject', '^(a?){30}a{30}\$')",
			'Regular expression evaluation exceeded internal limits.'
		);
	}

	public function testRegexpLimitOnlyOnEmptySubject() {
		// Only an empty subject exceeds the backtrack limit, so other subjects still match.
		$pattern = 'x|(?:a?|b?){20}(?!$)';
		$this->assertQuery(
			"SELECT 'x' REGEXP '$pattern' AS operator_result, REGEXP_LIKE('x', '$pattern') AS like_result"
		);
		$this->assertEquals(
			array(
				(object) array(
					'operator_result' => '1',
					'like_result'     => '1',
				),
			),
			$this->last_result
		);
		$this->assertQueryError(
			"SELECT REGEXP_LIKE('', '$pattern')",
			'Regular expression evaluation exceeded internal limits.'
		);
	}

	public function testRegexpJitStackLimit() {
		// A repeated group exhausts PHP's JIT stack after a few thousand characters.
		$subject = str_repeat( 'a', 20000 );
		if ( PHP_VERSION_ID < 70300 ) {
			// PHP 7.2 can't retry without JIT. With JIT off, its PCRE 8 recurses on
			// the C stack, and the default limit of 100,000 overflows the stack.
			$this->iniSet( 'pcre.recursion_limit', '1000' );
			$this->assertQueryError(
				"SELECT REGEXP_LIKE('$subject', '^(a|b)*\$')",
				'Regular expression evaluation exceeded internal limits.'
			);
			return;
		}
		$this->assertQuery(
			"SELECT
				'$subject' REGEXP '^(a|b)*\$' AS operator_result,
				REGEXP_LIKE('$subject', '^(a|b)*\$') AS like_result,
				LENGTH(REGEXP_SUBSTR('$subject', '(a|b)+')) AS substr_length,
				REGEXP_INSTR('$subject', '(a|b)+\$', 1, 1, 1) AS instr_result"
		);
		$this->assertEquals(
			array(
				(object) array(
					'operator_result' => '1',
					'like_result'     => '1',
					'substr_length'   => '20000',
					'instr_result'    => '20001',
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider regexpNegatedSetDepthLimitCases
	 */
	public function testRegexpNegatedSetUsesNativeDepthLimit( $separator, $pattern, $match_type ) {
		$this->iniSet( 'pcre.recursion_limit', '100' );
		$subject   = implode( $separator, array_fill( 0, 100, 'item' ) );
		$sql       = sprintf( "SELECT REGEXP_LIKE('%s', %s, '%s') AS r", $subject, $this->engine->quote( $pattern ), $match_type );
		$modifiers = 'c' === $match_type ? 'uX' : 'iuX';

		// Native matching can hit the depth limit when PHP runs without JIT.
		if ( false === preg_match( "/(*ANY)$pattern/$modifiers", $subject ) ) {
			$this->assertSame( PREG_RECURSION_LIMIT_ERROR, preg_last_error() );
			$this->assertQueryError( $sql, 'Regular expression evaluation exceeded internal limits.' );
			return;
		}

		$this->assertQuery( $sql );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public static function regexpNegatedSetDepthLimitCases() {
		return array(
			'case-sensitive letter' => array( 'x', '^[^x]+(x[^x]+)*$', 'c' ),
			'comma, default case'   => array( ',', '^[^,]+(,[^,]+)*$', '' ),
			'space, default case'   => array( ' ', '^[^ ]+( [^ ]+)*$', '' ),
			'digit, default case'   => array( '0', '^[^0]+(0[^0]+)*$', '' ),
			'escaped punctuation'   => array( '.', '^[^\.]+(\.[^\.]+)*$', '' ),
			'escaped bracket'       => array( ']', '^[^\]x]+(\][^\]x]+)*$', '' ),
			'letter range'          => array( 'a', '^[^a-d]+(a[^a-d]+)*$', '' ),
			'letter pair'           => array( 'x', '^[^xy]+(x[^xy]+)*$', '' ),
			'digit shorthand'       => array( '1', '^[^\d]+(1[^\d]+)*$', '' ),
			'POSIX class'           => array( '1', '^[^[:digit:]]+(1[^[:digit:]]+)*$', '' ),
			'letter then comma'     => array( ',', '^[^x,]+(,[^x,]+)*$', '' ),
			'comma then letter'     => array( ',', '^[^,x]+(,[^,x]+)*$', '' ),
			'punctuation pair'      => array( ',', '^[^,.]+(,[^,.]+)*$', '' ),
			'punctuation and class' => array( '@', '^[^@\s]+(@[^@\s]+)*$', '' ),
		);
	}

	public function testRegexpNegatedLetterUsesInterpreterDepthLimitOnOldPcre2() {
		$this->iniSet( 'pcre.recursion_limit', '100' );
		$subject = str_repeat( 'itemx', 100 );
		$pattern = '^([^x]+x)+$';
		$sql     = sprintf( "SELECT REGEXP_LIKE('%s', %s) AS r", $subject, $this->engine->quote( $pattern ) );

		$prefix = PHP_VERSION_ID >= 70300 && version_compare( explode( ' ', PCRE_VERSION )[0], '10.40', '<' ) ? '(*NO_JIT)' : '';
		if ( false === preg_match( "/$prefix(*ANY)$pattern/iuX", $subject ) ) {
			$this->assertSame( PREG_RECURSION_LIMIT_ERROR, preg_last_error() );
			$this->assertQueryError( $sql, 'Regular expression evaluation exceeded internal limits.' );
			return;
		}

		$this->assertQuery( $sql );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpLimitWithoutJit() {
		// Matching without JIT has a limit, too.
		if ( PHP_VERSION_ID < 70300 ) {
			// With JIT off, PHP 7.2's PCRE 8 recurses on the C stack, and the
			// default limit of 100,000 overflows the stack.
			$this->iniSet( 'pcre.recursion_limit', '1000' );
		}
		$subject = str_repeat( 'a', 200000 );
		$this->assertQueryError(
			"SELECT REGEXP_LIKE('$subject', '^(a|b)*\$')",
			'Regular expression evaluation exceeded internal limits.'
		);
	}

	public function testRegexpLegacyOperatorRegression() {
		// The legacy REGEXP operator must keep working alongside REGEXP_LIKE.
		$this->assertQuery( "SELECT 'abc' REGEXP 'ABC' AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT 'abc' REGEXP 'xyz' AS r" );
		$this->assertSame( '0', $this->last_result[0]->r );
	}

	public function testRegexpLegacyOperatorNullPropagation() {
		$this->assertQuery( "SELECT NULL REGEXP 'a' AS r" );
		$this->assertNull( $this->last_result[0]->r );
		$this->assertQuery( "SELECT 'a' RLIKE NULL AS r" );
		$this->assertNull( $this->last_result[0]->r );
	}

	public function testRegexpLegacyOperatorInvalidPattern() {
		$this->assertQueryError(
			"SELECT 'abc' REGEXP '(abc'",
			'Invalid regular expression: (abc.'
		);
		$this->assertQueryError(
			"SELECT 'abc' RLIKE ''",
			'Illegal argument to a regular expression.'
		);
	}

	public function testRegexpLegacyOperatorEscapedDelimiter() {
		$this->assertQuery( "SELECT '/' REGEXP '\\\\/' AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT '/' REGEXP '\\\\Q/\\\\E' AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpLegacyOperatorNumericOperands() {
		$this->assertQuery( "SELECT 123 REGEXP '^12' AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT 'x123' NOT REGEXP 123 AS r" );
		$this->assertSame( '0', $this->last_result[0]->r );
	}

	public function testRegexpLegacyOperatorUtf8Handling() {
		$this->assertQuery( "SELECT 'é' REGEXP '^.\$' AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT CAST(X'FF' AS CHAR) REGEXP BINARY CAST(X'FF' AS CHAR) AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpNulBytePattern() {
		// A pattern starting with a NUL byte is an ordinary case-insensitive pattern.
		// NUL bytes also match in quoted text and after a backslash.
		$this->assertQuery( 'CREATE TABLE nul_patterns (id INT PRIMARY KEY, s TEXT, p TEXT)' );
		$this->assertQuery(
			"INSERT INTO nul_patterns VALUES
				(1, X'610062', X'0042'),
				(2, 'aBc', X'0062'),
				(3, 'abc', 'B'),
				(4, X'61002F62', CONCAT('\\\\Qa', X'00', '/b\\\\E')),
				(5, X'610062', CONCAT('a\\\\', X'00', 'B'))"
		);
		$this->assertQuery(
			'SELECT
				s REGEXP p AS matched,
				s NOT REGEXP p AS not_matched,
				s REGEXP BINARY p AS binary_matched,
				REGEXP_LIKE(s, p) AS like_matched,
				REGEXP_INSTR(s, p) AS position
			FROM nul_patterns ORDER BY id'
		);
		$this->assertEquals(
			array(
				(object) array(
					'matched'        => '1',
					'not_matched'    => '0',
					'binary_matched' => '0',
					'like_matched'   => '1',
					'position'       => '2',
				),
				(object) array(
					'matched'        => '0',
					'not_matched'    => '1',
					'binary_matched' => '0',
					'like_matched'   => '0',
					'position'       => '0',
				),
				(object) array(
					'matched'        => '1',
					'not_matched'    => '0',
					'binary_matched' => '0',
					'like_matched'   => '1',
					'position'       => '2',
				),
				(object) array(
					'matched'        => '1',
					'not_matched'    => '0',
					'binary_matched' => '1',
					'like_matched'   => '1',
					'position'       => '1',
				),
				(object) array(
					'matched'        => '1',
					'not_matched'    => '0',
					'binary_matched' => '0',
					'like_matched'   => '1',
					'position'       => '1',
				),
			),
			$this->last_result
		);
	}

	public function testRegexpLegacyOperatorPrecedence() {
		// REGEXP binds tighter than comparison operators.
		$this->assertQuery(
			"SELECT
				1 = 'a' REGEXP 'a' AS a,
				0 = 'a' REGEXP 'b' AS b,
				'a' REGEXP 'a' = 1 AS c,
				1 = 'a' NOT REGEXP 'b' AS d,
				1 + 1 REGEXP '2' AS e,
				NOT 'a' REGEXP 'b' AS f"
		);
		$this->assertEquals(
			array(
				(object) array(
					'a' => '1',
					'b' => '1',
					'c' => '1',
					'd' => '1',
					'e' => '1',
					'f' => '1',
				),
			),
			$this->last_result
		);
	}

	public function testRegexpLegacyOperatorMatchesBinaryDataByBytes() {
		// Non-UTF-8 data is matched like MySQL binary strings: byte by byte and case-sensitively.
		$this->assertQuery( 'CREATE TABLE blobs (id INT PRIMARY KEY, b BLOB)' );
		$this->assertQuery( "INSERT INTO blobs VALUES (1, X'61FF62'), (2, NULL)" );
		$this->assertQuery(
			"SELECT
				b REGEXP 'a.b' AS any_byte,
				b REGEXP '^a.b\$' AS anchored,
				b REGEXP 'A' AS other_case,
				b NOT REGEXP 'zzz' AS negated,
				b REGEXP X'FF62' AS binary_pattern,
				b REGEXP X'FE' AS other_byte
			FROM blobs ORDER BY id"
		);
		$this->assertEquals(
			array(
				(object) array(
					'any_byte'       => '1',
					'anchored'       => '1',
					'other_case'     => '0',
					'negated'        => '1',
					'binary_pattern' => '1',
					'other_byte'     => '0',
				),
				(object) array(
					'any_byte'       => null,
					'anchored'       => null,
					'other_case'     => null,
					'negated'        => null,
					'binary_pattern' => null,
					'other_byte'     => null,
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider regexpBinaryLineBreakCases
	 */
	public function testRegexpBinaryLineBreaks( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpBinaryLineBreakCases() {
		// MySQL reads CR and LF as line breaks in binary data, but not the byte 0x85,
		// which is a part of characters like "ą" (0xC4 0x85).
		return array(
			'0x85 in a character' => array( "CAST('xąy' AS BINARY) REGEXP BINARY 'x.*y'", '1' ),
			'0x85 alone'          => array( "X'788579' REGEXP BINARY 'x.y'", '1' ),
			'CR'                  => array( "X'780D79' REGEXP BINARY 'x.y'", '0' ),
			'LF'                  => array( "X'780A79' REGEXP BINARY 'x.y'", '0' ),
		);
	}

	public function testRegexpLineBreaksInInvalidUtf8() {
		// Data that is not valid UTF-8 is matched as binary data.
		$this->assertQuery( 'CREATE TABLE blobs (id INT PRIMARY KEY, b BLOB)' );
		$this->assertQuery( "INSERT INTO blobs VALUES (1, X'78C485FF79')" );
		$this->assertQuery( "SELECT b REGEXP 'x.*y' AS r FROM blobs" );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpCachedPatterns() {
		// A pattern compiles differently for text and binary data, and for each match
		// type. The second row reuses the compiled patterns of the first one.
		$this->assertQuery( 'CREATE TABLE blobs (id INT PRIMARY KEY, b BLOB)' );
		$this->assertQuery( "INSERT INTO blobs VALUES (1, X'61FF62'), (2, X'61FF62')" );
		$this->assertQuery(
			"SELECT
				'aXb' REGEXP 'A.B' AS text_result,
				b REGEXP 'A.B' AS bytes_result,
				REGEXP_LIKE('aXb', 'A.B', 'c') AS match_case,
				REGEXP_LIKE('aXb', 'A.B', 'i') AS ignore_case
			FROM blobs ORDER BY id"
		);
		$row = (object) array(
			'text_result'  => '1',
			'bytes_result' => '0',
			'match_case'   => '0',
			'ignore_case'  => '1',
		);
		$this->assertEquals( array( $row, $row ), $this->last_result );
	}

	public function testRegexpMorePatternsThanCached() {
		$this->assertQuery( 'CREATE TABLE patterns (id INT PRIMARY KEY, s TEXT, p TEXT)' );
		$values = array();
		for ( $i = 1; $i <= 200; $i++ ) {
			$values[] = "($i, 'value $i', '^value $i\$')";
		}
		$this->assertQuery( 'INSERT INTO patterns VALUES ' . implode( ', ', $values ) );
		$this->assertQuery( 'SELECT COUNT(*) AS matched FROM patterns WHERE s REGEXP p' );
		$this->assertSame( '200', $this->last_result[0]->matched );
		$this->assertQuery( 'SELECT COUNT(*) AS matched FROM patterns a JOIN patterns b ON a.s REGEXP b.p' );
		$this->assertSame( '200', $this->last_result[0]->matched );
	}

	public function testRegexpLikeEscapedDelimiter() {
		$this->assertQuery( "SELECT REGEXP_LIKE('/', '\\\\/') AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_LIKE('/', '\\\\Q/\\\\E', 'c') AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpEscapedKIsLiteral() {
		// Like ICU, read "\K" as "K", also in a set. In quoted text, it stays "\K".
		$this->assertQuery(
			"SELECT
				REGEXP_LIKE('K', '\\\\K') AS letter,
				REGEXP_LIKE('ab', 'a\\\\Kb') AS no_reset,
				'aKb' REGEXP 'a\\\\Kb' AS operator_result,
				REGEXP_LIKE('K', '[\\\\K]') AS in_set,
				REGEXP_LIKE('\\\\K', '^\\\\Q\\\\K\\\\E\$') AS quoted"
		);
		$this->assertEquals(
			array(
				(object) array(
					'letter'          => '1',
					'no_reset'        => '0',
					'operator_result' => '1',
					'in_set'          => '1',
					'quoted'          => '1',
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider regexpUnterminatedQuoteCases
	 */
	public function testRegexpUnterminatedQuote( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpUnterminatedQuoteCases() {
		// Quoted text without "\E" runs to the end of the pattern, so a trailing backslash is literal.
		return array(
			'trailing backslash'           => array( "REGEXP_LIKE('a\\\\', '\\\\Qa\\\\')", '1' ),
			'trailing backslash, no match' => array( "REGEXP_LIKE('a', '\\\\Qa\\\\')", '0' ),
			'trailing backslash, operator' => array( "'a\\\\' REGEXP '\\\\Qa\\\\'", '1' ),
			'two trailing backslashes'     => array( "REGEXP_LIKE('a\\\\\\\\', '^\\\\Qa\\\\\\\\')", '1' ),
			'literal dot'                  => array( "REGEXP_LIKE('a.b', '^\\\\Qa.b')", '1' ),
			'literal dot, no match'        => array( "REGEXP_LIKE('axb', '^\\\\Qa.b')", '0' ),
			'empty'                        => array( "REGEXP_LIKE('', '\\\\Q')", '1' ),
		);
	}

	public function testRegexpLikeNumericOperands() {
		$this->assertQuery( 'SELECT REGEXP_LIKE(123, 2) AS r' );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	public function testRegexpUnicodeNewlineHandling() {
		$this->assertQuery( "SELECT REGEXP_LIKE(CAST(X'610D62' AS CHAR), 'a.b', 'c') AS r" );
		$this->assertSame( '0', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_LIKE(CAST(X'610D62' AS CHAR), '^b', 'cm') AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_LIKE(CAST(X'610D62' AS CHAR), 'a.b', 'cu') AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_LIKE(CAST(X'61E280A862' AS CHAR), '^b', 'cm') AS r" );
		$this->assertSame( '1', $this->last_result[0]->r );
	}

	/**
	 * @dataProvider regexpReplaceBasicCases
	 */
	public function testRegexpReplaceBasic( $expr, $pattern, $replacement, $expected ) {
		$this->assertQuery(
			sprintf(
				"SELECT REGEXP_REPLACE('%s', '%s', '%s') AS r",
				addslashes( $expr ),
				addslashes( $pattern ),
				addslashes( $replacement )
			)
		);
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpReplaceBasicCases() {
		return array(
			'simple'           => array( 'abcabc', 'b', 'X', 'aXcaXc' ),
			'no match'         => array( 'abc', 'z', 'X', 'abc' ),
			'quantifier'       => array( 'aabbcc', 'b+', 'B', 'aaBcc' ),
			'groups'           => array( 'John Doe', '(\\w+) (\\w+)', '$2 $1', 'Doe John' ),
			'case-insensitive' => array( 'ABC', 'abc', 'x', 'x' ),
		);
	}

	/**
	 * @dataProvider regexpReplaceErrors
	 */
	public function testRegexpReplaceErrors( $sql, $message ) {
		$this->assertQueryError( "SELECT $sql", $message );
	}

	public static function regexpReplaceErrors() {
		// Like MySQL, check the pattern and pos before NULL arguments make the result NULL.
		$pos_error = "Incorrect parameters in the call to native function 'regexp_replace'";
		return array(
			'pos zero'                             => array( "REGEXP_REPLACE('abc', 'a', 'X', 0)", $pos_error ),
			'pos negative'                         => array( "REGEXP_REPLACE('abc', 'a', 'X', -1)", $pos_error ),
			'pos zero, empty subject'              => array( "REGEXP_REPLACE('', 'a', 'X', 0)", $pos_error ),
			'pos zero, NULL subject'               => array( "REGEXP_REPLACE(NULL, 'a', 'X', 0)", $pos_error ),
			'pos zero, NULL pattern'               => array( "REGEXP_REPLACE('abc', NULL, 'X', 0)", $pos_error ),
			'pos zero, NULL replacement'           => array( "REGEXP_REPLACE('abc', 'a', NULL, 0)", $pos_error ),
			'invalid pattern, pos zero'            => array( "REGEXP_REPLACE('abc', '(', 'X', 0)", 'Invalid regular expression: (.' ),
			'invalid pattern, NULL subject'        => array( "REGEXP_REPLACE(NULL, '(', 'X')", 'Invalid regular expression: (.' ),
			'invalid pattern, NULL pos'            => array( "REGEXP_REPLACE('abc', '(', 'X', NULL)", 'Invalid regular expression: (.' ),
			'empty pattern, NULL subject'          => array( "REGEXP_REPLACE(NULL, '', 'X')", 'Illegal argument to a regular expression.' ),
			'pos two past end'                     => array( "REGEXP_REPLACE('abc', 'a', 'X', 5)", 'Index out of bounds in regular expression search.' ),
			'pos far past end'                     => array( "REGEXP_REPLACE('abc', 'a', 'X', 10)", 'Index out of bounds in regular expression search.' ),
			'invalid match type'                   => array( "REGEXP_REPLACE('abc', 'a', 'X', 1, 0, 'x')", 'Incorrect arguments to regexp_replace' ),
			'invalid match type, NULL subject'     => array( "REGEXP_REPLACE(NULL, 'a', 'X', 1, 0, 'x')", 'Incorrect arguments to regexp_replace' ),
			'invalid match type, NULL replacement' => array( "REGEXP_REPLACE('abc', 'a', NULL, 1, 0, 'x')", 'Incorrect arguments to regexp_replace' ),
			'extra argument'                       => array(
				"REGEXP_REPLACE('abc', 'a', 'x', 1, 0, 'c', 'extra')",
				'SQLSTATE[HY000]: General error: 1 wrong number of arguments to function REGEXP_REPLACE()',
			),
		);
	}

	/**
	 * @dataProvider regexpReplaceFullCases
	 */
	public function testRegexpReplaceFull( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpReplaceFullCases() {
		return array(
			// pos: only replace from position 3 onward (1-based, character).
			'pos=3'                   => array( "REGEXP_REPLACE('abcabc', 'b', 'X', 3)", 'abcaXc' ),
			// occurrence=1: replace only the first match after pos.
			'occurrence=1 from start' => array( "REGEXP_REPLACE('abcabc', 'b', 'X', 1, 1)", 'aXcabc' ),
			// occurrence=2 from start.
			'occurrence=2 from start' => array( "REGEXP_REPLACE('abcabc', 'b', 'X', 1, 2)", 'abcaXc' ),
			// occurrence=0 means all matches from pos.
			'occurrence=0 from pos 3' => array( "REGEXP_REPLACE('abcabc', 'b', 'X', 3, 0)", 'abcaXc' ),
			// match_type c with default pos/occurrence.
			'match_type c'            => array( "REGEXP_REPLACE('ABC', 'abc', 'x', 1, 0, 'c')", 'ABC' ),
			// match_type i.
			'match_type i'            => array( "REGEXP_REPLACE('ABC', 'abc', 'x', 1, 0, 'i')", 'x' ),
			// Multi-byte pos: skip the first character, replace only in the rest.
			'multibyte pos'           => array( "REGEXP_REPLACE('éabc', 'a', 'X', 2)", 'éXbc' ),
			// MySQL allows pos = char_count + 1.
			'pos one past end'        => array( "REGEXP_REPLACE('abc', 'a', 'X', 4)", 'abc' ),
			'zero-width at end'       => array( "REGEXP_REPLACE('abc', '\$', 'X', 4)", 'abcX' ),
			'null expr'               => array( "REGEXP_REPLACE(NULL, 'a', 'b')", null ),
			'null pattern'            => array( "REGEXP_REPLACE('abc', NULL, 'b')", null ),
			'null replacement'        => array( "REGEXP_REPLACE('abc', 'a', NULL)", null ),
			// A NULL match_type returns NULL before the pattern and pos are checked.
			'null match_type first'   => array( "REGEXP_REPLACE('abc', '(abc', 'x', 0, 0, NULL)", null ),
			// A NULL occurrence returns NULL before pos is checked.
			'null occurrence, pos 0'  => array( "REGEXP_REPLACE('abc', 'a', 'x', 0, NULL)", null ),
		);
	}

	public function testRegexpReplaceNumericOperands() {
		$this->assertQuery( "SELECT REGEXP_REPLACE(123, '2', 9) AS r" );
		$this->assertSame( '193', $this->last_result[0]->r );
	}

	public function testRegexpReplaceOccurrenceBeyondMatches() {
		// MySQL: if occurrence exceeds the number of matches, return subject unchanged.
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', 'a', 'X', 1, 5) AS r" );
		$this->assertSame( 'abc', $this->last_result[0]->r );
	}

	public function testRegexpReplaceNegativeOccurrenceClamped() {
		// MySQL clamps negative occurrence to 1; 0 still means "replace all".
		$this->assertQuery( "SELECT REGEXP_REPLACE('abcabc', 'b', 'X', 1, -100) AS r" );
		$this->assertSame( 'aXcabc', $this->last_result[0]->r );
	}

	public function testRegexpReplaceOccurrenceBackreferenceForms() {
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(a)(b)(c)', '\$2\$1', 1, 1) AS r" );
		$this->assertSame( 'ba', $this->last_result[0]->r );
	}

	public function testRegexpReplaceBraceBackrefIsInvalid() {
		// MySQL/ICU rejects "${N}"; only named groups are referenced with braces.
		$this->assertQueryError(
			"SELECT REGEXP_REPLACE('abc', '(a)(b)(c)', '\${2}\${1}', 1, 1)",
			'A capture group has an invalid name.'
		);
	}

	public function testRegexpReplaceNamedGroupReference() {
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<x>b)', '[\${x}]') AS r" );
		$this->assertSame( 'a[b]c', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<x>b)(?<y>c)', '[\${y}\${x}\$1]') AS r" );
		$this->assertSame( 'a[cbb]', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<x1>b)', '[\${x1}]') AS r" );
		$this->assertSame( 'a[b]c', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<B>b)', '[\${B}]') AS r" );
		$this->assertSame( 'a[b]c', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<x>b)', '[\${x}1]') AS r" );
		$this->assertSame( 'a[b1]c', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(?<x>b)', '\\\\\${x}') AS r" );
		$this->assertSame( 'a${x}c', $this->last_result[0]->r );

		// Unmatched named groups expand to an empty string.
		$this->assertQuery( "SELECT REGEXP_REPLACE('ac', '(?<x>b)?c', '[\${x}]') AS r" );
		$this->assertSame( 'a[]', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', 'a(?<x>b)?', '[\${x}]') AS r" );
		$this->assertSame( '[]', $this->last_result[0]->r );
	}

	public function testRegexpReplaceInvalidNamedGroupReference() {
		$cases = array(
			array( '(?<x>b)', '[${x]' ),
			array( '(?<x>b)', '[${}]' ),
			array( '(?<x>b)', '[${y}]' ),
			array( '(?<x>b)', '[${ x}]' ),
			array( '(?<x>b)', '[$x]' ),
			array( '(?<ab>b)', '[${a}]' ),
			array( '(?<B>b)', '[${b}]' ),
			// ICU names in "${name}" exclude the digit 0.
			array( '(?<x0>b)', '[${x0}]' ),
		);
		foreach ( $cases as $case ) {
			list( $pattern, $replacement ) = $case;
			$this->assertQueryError(
				"SELECT REGEXP_REPLACE('abc', '$pattern', '$replacement')",
				'A capture group has an invalid name.'
			);
		}
	}

	public function testRegexpReplaceBackslashDigitIsLiteral() {
		// MySQL strips backslash before any character; "\2\1" becomes "21".
		$this->assertQuery( "SELECT REGEXP_REPLACE('xyzabc', '(a)(b)(c)', '\\\\2\\\\1', 1, 1) AS r" );
		$this->assertSame( 'xyz21', $this->last_result[0]->r );
	}

	public function testRegexpReplaceFullMatchBackref() {
		// "$0" is the whole match.
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', 'b', '[\$0]') AS r" );
		$this->assertSame( 'a[b]c', $this->last_result[0]->r );
	}

	public function testRegexpReplaceBackslashZeroIsLiteral() {
		// "\0" is literal "0", not the full match.
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', 'b', '[\\\\0]') AS r" );
		$this->assertSame( 'a[0]c', $this->last_result[0]->r );
	}

	public function testRegexpReplaceDollarDigitGreedyFallback() {
		// "$10" with a single capture group is "$1" followed by literal "0".
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', '(b)', '[\$10]') AS r" );
		$this->assertSame( 'a[b0]c', $this->last_result[0]->r );
	}

	public function testRegexpReplaceDollarWithoutDigitErrors() {
		$this->assertQueryError(
			"SELECT REGEXP_REPLACE('abc', 'b', 'x\$y')",
			'A capture group has an invalid name.'
		);
	}

	public function testRegexpReplaceDollarOutOfBoundsErrors() {
		$this->assertQueryError(
			"SELECT REGEXP_REPLACE('abc', '(b)', '[\$9]')",
			'Index out of bounds in regular expression search.'
		);
	}

	public function testRegexpReplacePreservesNumericCaptureIndexes() {
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', '(?<x>a)(?<y>b)?', '[\$2]') AS r" );
		$this->assertSame( '[]', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', '(a)|(b)', '[\$2]') AS r" );
		$this->assertSame( '[]', $this->last_result[0]->r );
	}

	public function testRegexpReplaceTrailingUnmatchedGroups() {
		// Unmatched groups at the end of the pattern still count as groups.
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', 'a(b)?', '[\$1]') AS r" );
		$this->assertSame( '[]', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('aa', 'a(b)?', '[\$1]') AS r" );
		$this->assertSame( '[][]', $this->last_result[0]->r );

		// "$10" refers to the tenth group even when groups 2-10 did not match.
		$pattern = '(a)(b)?(c)?(d)?(e)?(f)?(g)?(h)?(i)?(j)?';
		$this->assertQuery( "SELECT REGEXP_REPLACE('ab', '$pattern', '[\$10]') AS r" );
		$this->assertSame( '[]', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('ab', '$pattern', '[\$11]') AS r" );
		$this->assertSame( '[a1]', $this->last_result[0]->r );
	}

	public function testRegexpReplaceTrailingBackslashDropped() {
		// Trailing lone backslash is dropped (matches MySQL).
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', 'a', 'x\\\\') AS r" );
		$this->assertSame( 'x', $this->last_result[0]->r );
	}

	public function testRegexpReplaceBackslashLetterIsLiteral() {
		// "\q" -> "q" (backslash stripped before any char, including letters).
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', 'b', '[\\\\q]') AS r" );
		$this->assertSame( 'a[q]c', $this->last_result[0]->r );
	}

	public function testRegexpReplaceOccurrenceLookbehind() {
		// A lookbehind sees the text before the match, also when only one match is replaced.
		$this->assertQuery( "SELECT REGEXP_REPLACE('abcabc', '(?<=a)b', 'X', 1, 1) AS r" );
		$this->assertSame( 'aXcabc', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abcabc', '(?<=a)b', 'X', 1, 2) AS r" );
		$this->assertSame( 'abcaXc', $this->last_result[0]->r );
	}

	public function testRegexpReplaceLookbehindAcrossPos() {
		// The lookbehind sees bytes before pos because the full subject is kept.
		$this->assertQuery( "SELECT REGEXP_REPLACE('ab', '(?<=a)b', 'X', 2) AS r" );
		$this->assertSame( 'aX', $this->last_result[0]->r );
	}

	public function testRegexpReplaceOccurrenceZeroWidth() {
		// Zero-width match at a word boundary.
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc def', '\\\\b', '|', 1, 1) AS r" );
		$this->assertSame( '|abc def', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc def', '\\\\b', '|', 1, 2) AS r" );
		$this->assertSame( 'abc| def', $this->last_result[0]->r );
	}

	public function testRegexpReplaceOccurrenceLiteralEscapes() {
		// \\ -> literal backslash in the replacement. SQL string literal tricks:
		// PHP source "\\\\\\\\" is 4 backslashes, which SQL parses as 2 backslashes
		// received by the function; the replacement grammar expander folds those
		// to a single literal backslash.
		$this->assertQuery( "SELECT REGEXP_REPLACE('a', 'a', '\\\\\\\\', 1, 1) AS r" );
		$this->assertSame( '\\', $this->last_result[0]->r );
	}

	public function testRegexpReplaceEmptyReplacement() {
		$this->assertQuery( "SELECT REGEXP_REPLACE('abc', 'b', '') AS r" );
		$this->assertSame( 'ac', $this->last_result[0]->r );
	}

	public function testRegexpReplaceLeavesEmptySubjectUnchanged() {
		$this->assertQuery( "SELECT REGEXP_REPLACE('', '\$', 'X') AS r" );
		$this->assertSame( '', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_REPLACE('', '\$', '\$x') AS r" );
		$this->assertSame( '', $this->last_result[0]->r );
	}

	/**
	 * @dataProvider regexpMatchEndAnchorCases
	 */
	public function testRegexpMatchEndAnchor( $sql, $expected ) {
		// Like in ICU, "\G" matches only at the start of the subject and where the
		// previous match ended. So it doesn't match at pos, or after an empty match.
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpMatchEndAnchorCases() {
		return array(
			'REGEXP_REPLACE, empty matches'     => array( "REGEXP_REPLACE('abc', '\\\\G', '-')", '-abc' ),
			'REGEXP_REPLACE, after a match'     => array( "REGEXP_REPLACE('aab', '\\\\Ga', '-')", '--b' ),
			'REGEXP_REPLACE, after empty match' => array( "REGEXP_REPLACE('000123', '\\\\G0*', 'x')", 'xx123' ),
			'REGEXP_REPLACE, pos'               => array( "REGEXP_REPLACE('aab', '\\\\Ga', '-', 2)", 'aab' ),
			'REGEXP_REPLACE, second occurrence' => array( "REGEXP_REPLACE('aab', '\\\\Ga', '-', 1, 2)", 'a-b' ),
			'REGEXP_REPLACE, in a comment'      => array( "REGEXP_REPLACE('aa', '(?#\\\\G)a', 'x', 2)", 'ax' ),
			'REGEXP_REPLACE, escaped backslash' => array( "REGEXP_REPLACE('a\\\\Gb', '\\\\\\\\G', '-', 2)", 'a-b' ),

			'REGEXP_SUBSTR, after empty match'  => array( "REGEXP_SUBSTR('abc', '\\\\G', 1, 2)", null ),
			'REGEXP_SUBSTR, pos'                => array( "REGEXP_SUBSTR('abc', '\\\\G.', 2)", null ),
			'REGEXP_SUBSTR, in a comment'       => array( "REGEXP_SUBSTR('aa', '(?#\\\\G)a', 2)", 'a' ),
			'REGEXP_SUBSTR, second occurrence'  => array( "REGEXP_SUBSTR('abc', '\\\\G.', 1, 2)", 'b' ),

			// REGEXP_INSTR() searches the subject from pos on, as if it started there.
			'REGEXP_INSTR, after empty match'   => array( "REGEXP_INSTR('abc', '\\\\G', 1, 2)", '0' ),
			'REGEXP_INSTR, pos'                 => array( "REGEXP_INSTR('abc', '\\\\G.', 2)", '2' ),
			'REGEXP_INSTR, second occurrence'   => array( "REGEXP_INSTR('abc', '\\\\G.', 2, 2)", '3' ),
			'REGEXP_INSTR, in a comment'        => array( "REGEXP_INSTR('aa', '(?#\\\\G)a', 1, 2)", '2' ),
		);
	}

	/**
	 * @dataProvider regexpSubstrCases
	 */
	public function testRegexpSubstr( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpSubstrCases() {
		return array(
			'basic match'            => array( "REGEXP_SUBSTR('abc123def', '[0-9]+')", '123' ),
			'no match'               => array( "REGEXP_SUBSTR('abcdef', '[0-9]+')", null ),
			'pos'                    => array( "REGEXP_SUBSTR('abc123def456', '[0-9]+', 5)", '23' ),
			'pos with occurrence=2'  => array( "REGEXP_SUBSTR('abc123def456', '[0-9]+', 5, 2)", '456' ),
			'occurrence'             => array( "REGEXP_SUBSTR('a1 b2 c3', '[a-z][0-9]', 1, 2)", 'b2' ),
			'occurrence too high'    => array( "REGEXP_SUBSTR('a1 b2', '[a-z][0-9]', 1, 5)", null ),
			'match_type c'           => array( "REGEXP_SUBSTR('ABC', 'abc', 1, 1, 'c')", null ),
			'multibyte match'        => array( "REGEXP_SUBSTR('café', 'é')", 'é' ),
			// MySQL allows pos = char_count + 1.
			'pos one past end'       => array( "REGEXP_SUBSTR('abc', 'a', 4)", null ),
			'zero-width at end'      => array( "REGEXP_SUBSTR('abc', '\$', 4)", '' ),
			'null expr'              => array( 'REGEXP_SUBSTR(NULL, \'abc\')', null ),
			'null pattern'           => array( "REGEXP_SUBSTR('abc', NULL)", null ),
			'null pos'               => array( "REGEXP_SUBSTR('abc', 'a', NULL)", null ),
			'null occurrence'        => array( "REGEXP_SUBSTR('abc', 'a', 1, NULL)", null ),
			'null match_type'        => array( "REGEXP_SUBSTR('abc', 'a', 1, 1, NULL)", null ),
			// A NULL match_type returns NULL before the pattern and pos are checked.
			'null match_type first'  => array( "REGEXP_SUBSTR('abc', '(abc', 0, 1, NULL)", null ),
			// A NULL occurrence returns NULL before pos is checked.
			'null occurrence, pos 0' => array( "REGEXP_SUBSTR('abc', 'a', 0, NULL)", null ),
		);
	}

	/**
	 * @dataProvider regexpSubstrErrors
	 */
	public function testRegexpSubstrErrors( $sql, $message ) {
		$this->assertQueryError( "SELECT $sql", $message );
	}

	public static function regexpSubstrErrors() {
		// Like MySQL, check the pattern and pos before NULL arguments make the result NULL.
		$pos_error = "Incorrect parameters in the call to native function 'regexp_substr'";
		return array(
			'invalid pattern'                  => array( "REGEXP_SUBSTR('abc', '(abc')", 'Invalid regular expression: (abc.' ),
			'invalid pattern, pos zero'        => array( "REGEXP_SUBSTR('abc', '(', 0)", 'Invalid regular expression: (.' ),
			'invalid pattern, NULL subject'    => array( "REGEXP_SUBSTR(NULL, '(')", 'Invalid regular expression: (.' ),
			'invalid pattern, NULL occurrence' => array( "REGEXP_SUBSTR('abc', '(', 1, NULL)", 'Invalid regular expression: (.' ),
			'empty pattern, NULL subject'      => array( "REGEXP_SUBSTR(NULL, '')", 'Illegal argument to a regular expression.' ),
			'invalid match type'               => array( "REGEXP_SUBSTR('abc', 'a', 1, 1, 'x')", 'Incorrect arguments to regexp_substr' ),
			'invalid match type, NULL subject' => array( "REGEXP_SUBSTR(NULL, 'a', 1, 1, 'x')", 'Incorrect arguments to regexp_substr' ),
			'invalid match type, NULL pos'     => array( "REGEXP_SUBSTR('abc', 'a', NULL, 1, 'x')", 'Incorrect arguments to regexp_substr' ),
			'pos zero'                         => array( "REGEXP_SUBSTR('abc', 'a', 0)", $pos_error ),
			'pos negative'                     => array( "REGEXP_SUBSTR('abc', 'a', -1)", $pos_error ),
			'pos zero, empty subject'          => array( "REGEXP_SUBSTR('', 'a', 0)", $pos_error ),
			'pos zero, NULL subject'           => array( "REGEXP_SUBSTR(NULL, 'a', 0)", $pos_error ),
			'pos zero, NULL pattern'           => array( "REGEXP_SUBSTR('abc', NULL, 0)", $pos_error ),
			'pos two past end'                 => array( "REGEXP_SUBSTR('abc', 'a', 5)", 'Index out of bounds in regular expression search.' ),
			'pos far past end'                 => array( "REGEXP_SUBSTR('abc', 'a', 10)", 'Index out of bounds in regular expression search.' ),
			'extra argument'                   => array(
				"REGEXP_SUBSTR('abc', 'a', 1, 1, 'c', 'extra')",
				'SQLSTATE[HY000]: General error: 1 wrong number of arguments to function REGEXP_SUBSTR()',
			),
		);
	}

	public function testRegexpSubstrOccurrenceClampedToOne() {
		// MySQL clamps occurrence <= 0 to 1.
		$this->assertQuery( "SELECT REGEXP_SUBSTR('abcabc', 'b', 1, 0) AS r" );
		$this->assertSame( 'b', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_SUBSTR('abcabc', 'b', 1, -5) AS r" );
		$this->assertSame( 'b', $this->last_result[0]->r );
	}

	public function testRegexpSubstrLookbehindAcrossPos() {
		// The lookbehind sees bytes before pos because the full subject is kept.
		$this->assertQuery( "SELECT REGEXP_SUBSTR('ab', '(?<=a)b', 2) AS r" );
		$this->assertSame( 'b', $this->last_result[0]->r );
	}

	public function testRegexpSubstrNumericSubject() {
		$this->assertQuery( "SELECT REGEXP_SUBSTR(123, '2') AS r" );
		$this->assertSame( '2', $this->last_result[0]->r );
	}

	/**
	 * @dataProvider regexpInstrCases
	 */
	public function testRegexpInstr( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpInstrCases() {
		return array(
			'basic'                  => array( "REGEXP_INSTR('dog cat dog', 'dog')", '1' ),
			'no match'               => array( "REGEXP_INSTR('abc', 'xyz')", '0' ),
			'second match'           => array( "REGEXP_INSTR('dog cat dog', 'dog', 1, 2)", '9' ),
			'pos skips first match'  => array( "REGEXP_INSTR('dog cat dog', 'dog', 5)", '9' ),
			'return_option=1 (end)'  => array( "REGEXP_INSTR('dog cat dog', 'dog', 1, 1, 1)", '4' ),
			'match_type c miss'      => array( "REGEXP_INSTR('DOG', 'dog', 1, 1, 0, 'c')", '0' ),
			'multibyte position'     => array( "REGEXP_INSTR('café123', '[0-9]+')", '5' ),
			'null expr'              => array( "REGEXP_INSTR(NULL, 'abc')", null ),
			'null pattern'           => array( "REGEXP_INSTR('abc', NULL)", null ),
			// A NULL match_type returns NULL before the pattern and pos are checked.
			'null match_type first'  => array( "REGEXP_INSTR('abc', '(abc', 0, 1, 0, NULL)", null ),
			// NULL arguments return NULL before pos is checked.
			'null expr, pos 0'       => array( "REGEXP_INSTR(NULL, 'a', 0)", null ),
			'null expr, pos -1'      => array( "REGEXP_INSTR(NULL, 'a', -1)", null ),
			'null expr, pos 5'       => array( "REGEXP_INSTR(NULL, 'a', 5)", null ),
			'null pattern, pos 0'    => array( "REGEXP_INSTR('abc', NULL, 0)", null ),
			'null occurrence, pos 0' => array( "REGEXP_INSTR('abc', 'a', 0, NULL)", null ),
		);
	}

	/**
	 * @dataProvider regexpInstrErrors
	 */
	public function testRegexpInstrErrors( $sql, $message ) {
		$this->assertQueryError( "SELECT $sql", $message );
	}

	public static function regexpInstrErrors() {
		$return_option = 'Incorrect arguments to regexp_instr: return_option must be 1 or 0.';
		return array(
			'invalid pattern'                        => array( "REGEXP_INSTR('abc', '(abc')", 'Invalid regular expression: (abc.' ),
			// Like MySQL, check the pattern before NULL arguments make the result NULL.
			'invalid pattern, NULL subject'          => array( "REGEXP_INSTR(NULL, '(')", 'Invalid regular expression: (.' ),
			'invalid pattern, NULL return_option'    => array( "REGEXP_INSTR('abc', '(', 1, 1, NULL)", 'Invalid regular expression: (.' ),
			'empty pattern, NULL subject'            => array( "REGEXP_INSTR(NULL, '')", 'Illegal argument to a regular expression.' ),
			'invalid match type'                     => array( "REGEXP_INSTR('abc', 'a', 1, 1, 0, 'x')", 'Incorrect arguments to regexp_instr' ),
			'invalid match type, NULL subject'       => array( "REGEXP_INSTR(NULL, 'a', 1, 1, 0, 'x')", 'Incorrect arguments to regexp_instr' ),
			'invalid match type, NULL return_option' => array( "REGEXP_INSTR('abc', 'a', 1, 1, NULL, 'x')", 'Incorrect arguments to regexp_instr' ),
			'pos zero'                               => array( "REGEXP_INSTR('abc', 'a', 0)", 'Index out of bounds in regular expression search.' ),
			// Unlike REGEXP_SUBSTR() and REGEXP_REPLACE(), pos can't be one past the end.
			'pos one past end'                       => array( "REGEXP_INSTR('abc', 'a', 4)", 'Index out of bounds in regular expression search.' ),
			'pos far past end'                       => array( "REGEXP_INSTR('abc', 'a', 10)", 'Index out of bounds in regular expression search.' ),
			'invalid return_option'                  => array( "REGEXP_INSTR('abc', 'a', 1, 1, 2)", $return_option ),
			'invalid return_option, NULL subject'    => array( "REGEXP_INSTR(NULL, 'a', 1, 1, 2)", $return_option ),
			'invalid return_option, NULL match type' => array( "REGEXP_INSTR('abc', 'a', 1, 1, 2, NULL)", $return_option ),
			'invalid return_option and match type'   => array( "REGEXP_INSTR('abc', 'a', 1, 1, 2, 'x')", $return_option ),
			'extra argument'                         => array(
				"REGEXP_INSTR('abc', 'a', 1, 1, 0, 'c', 'extra')",
				'SQLSTATE[HY000]: General error: 1 wrong number of arguments to function REGEXP_INSTR()',
			),
		);
	}

	public function testRegexpInstrEmptySubjectSkipsPosCheck() {
		// MySQL does not check pos for an empty subject and reports a match at pos.
		$cases = array(
			"'a', 2"  => '0',
			"'^', 5"  => '5',
			"'^', -3" => '-3',
		);
		foreach ( $cases as $args => $expected ) {
			$this->assertQuery( "SELECT REGEXP_INSTR('', $args) AS r" );
			$this->assertSame( $expected, $this->last_result[0]->r, $args );
		}

		$this->assertQueryError(
			"SELECT REGEXP_INSTR('', '(', 2)",
			'Invalid regular expression: (.'
		);
	}

	public function testRegexpInstrOccurrenceClampedToOne() {
		// MySQL clamps occurrence <= 0 to 1.
		$this->assertQuery( "SELECT REGEXP_INSTR('abcabc', 'b', 1, 0) AS r" );
		$this->assertSame( '2', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_INSTR('abcabc', 'b', 1, -5) AS r" );
		$this->assertSame( '2', $this->last_result[0]->r );
	}

	public function testRegexpInstrStraddlingMatch() {
		// A match that starts before pos is not returned; the next match at or
		// after pos is returned instead.
		$this->assertQuery( "SELECT REGEXP_INSTR('abc123def', '[0-9]+', 5) AS r" );
		$this->assertSame( '5', $this->last_result[0]->r );
	}

	public function testRegexpInstrMultibyteReturnOptionEnd() {
		// Multibyte match ('é' is 2 bytes) with return_option=1 (one past end).
		// 'aéb' char positions: a=1, é=2, b=3. 'é' matches at char 2, end char position = 3.
		$this->assertQuery( "SELECT REGEXP_INSTR('aéb', 'é', 1, 1, 1) AS r" );
		$this->assertSame( '3', $this->last_result[0]->r );
	}

	public function testRegexpInstrPatternIsRelativeToPos() {
		$this->assertQuery( "SELECT REGEXP_INSTR('abc', '^b', 2) AS r" );
		$this->assertSame( '2', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_INSTR('ab', '(?<=a)b', 2) AS r" );
		$this->assertSame( '0', $this->last_result[0]->r );
	}

	public function testRegexpInstrNumericSubject() {
		$this->assertQuery( "SELECT REGEXP_INSTR(123, '2') AS r" );
		$this->assertSame( '2', $this->last_result[0]->r );
	}

	public function testRegexpEmptyPatternRejected() {
		// MySQL rejects the empty pattern with ERROR 3685.
		$this->assertQueryError(
			"SELECT REGEXP_LIKE('abc', '')",
			'Illegal argument to a regular expression.'
		);
		$this->assertQueryError(
			"SELECT REGEXP_REPLACE('abc', '', 'x')",
			'Illegal argument to a regular expression.'
		);
		$this->assertQueryError(
			"SELECT REGEXP_SUBSTR('abc', '')",
			'Illegal argument to a regular expression.'
		);
		$this->assertQueryError(
			"SELECT REGEXP_INSTR('abc', '')",
			'Illegal argument to a regular expression.'
		);
	}

	/**
	 * @dataProvider regexpEmptyMatchSteppingCases
	 */
	public function testRegexpEmptyMatchStepping( $sql, $expected ) {
		// Like in ICU, the search continues one character after an empty match, even
		// when the pattern could match a non-empty string at the same position.
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpEmptyMatchSteppingCases() {
		return array(
			'lazy star'                 => array( "REGEXP_REPLACE('aaa', 'a*?', '[\$0]')", '[]a[]a[]a[]' ),
			'lazy optional'             => array( "REGEXP_REPLACE('aaa', 'a??', '[\$0]')", '[]a[]a[]a[]' ),
			'empty alternative first'   => array( "REGEXP_REPLACE('aaa', '|a', '[\$0]')", '[]a[]a[]a[]' ),
			'boundary alternative'      => array( "REGEXP_REPLACE('ab', '\\\\b|a', '[\$0]')", '[]ab[]' ),
			'anchor alternative'        => array( "REGEXP_REPLACE('abc', '^|b', '[\$0]')", '[]a[b]c' ),
			'lookahead alternative'     => array( "REGEXP_REPLACE('ab', '(?=b)|a', '[\$0]')", '[a][]b' ),
			'greedy, ends with empty'   => array( "REGEXP_REPLACE('aaa', 'a*', '[\$0]')", '[aaa][]' ),
			'greedy, starts with empty' => array( "REGEXP_REPLACE('baaa', 'a*', '[\$0]')", '[]b[aaa][]' ),
			'multibyte character'       => array( "REGEXP_REPLACE('éa', 'a*?', '[\$0]')", '[]é[]a[]' ),
			'astral character'          => array( "REGEXP_REPLACE('a😀b', 'x*', '[\$0]')", '[]a[]😀[]b[]' ),
			'replace second'            => array( "REGEXP_REPLACE('aaa', 'a*?', '[\$0]', 1, 2)", 'a[]aa' ),
			'replace past the matches'  => array( "REGEXP_REPLACE('ab', '\\\\b|a', '[\$0]', 1, 3)", 'ab' ),
			'substr, empty match'       => array( "REGEXP_SUBSTR('aaa', 'a*?', 1, 2)", '' ),
			'substr, one past the end'  => array( "REGEXP_SUBSTR('aaa', 'a*?', 1, 4)", '' ),
			'substr, after an empty'    => array( "REGEXP_SUBSTR('baaa', 'a*', 1, 2)", 'aaa' ),
			'substr, no more matches'   => array( "REGEXP_SUBSTR('aaa', 'a*', 1, 3)", null ),
			'instr, empty match'        => array( "REGEXP_INSTR('aaa', 'a*?', 1, 3)", '3' ),
			'instr, boundary'           => array( "REGEXP_INSTR('ab', '\\\\b|a', 1, 2)", '3' ),
			'instr, astral character'   => array( "REGEXP_INSTR('a😀b', 'x*', 1, 3)", '3' ),
			'instr, no more matches'    => array( "REGEXP_INSTR('aaa', 'a*', 1, 3)", '0' ),
		);
	}

	public function testRegexpAstralPlaneCharacter() {
		// 4-byte UTF-8 encodes as one code point; char offsets should reflect that.
		// "x😀y" has three characters (x at 1, 😀 at 2, y at 3).
		$this->assertQuery( "SELECT REGEXP_SUBSTR('x😀y', '.', 2) AS r" );
		$this->assertSame( '😀', $this->last_result[0]->r );
		$this->assertQuery( "SELECT REGEXP_INSTR('😀z', 'z', 1, 1, 1) AS r" );
		$this->assertSame( '3', $this->last_result[0]->r );
	}

	public function testRegexpEscapedKInLookbehind() {
		// "\K" is a literal "K". In PCRE, it could move the start of a match in a lookbehind
		// to before the search, so that the next search found the same match forever.
		$this->assertQuery(
			"SELECT
				REGEXP_REPLACE('ab', '(?<=\\\\Ka)', 'X') AS replace_result,
				REGEXP_REPLACE('Kab', '(?<=\\\\Ka)', 'X') AS replace_after_k,
				REGEXP_SUBSTR('ab', '(?<=\\\\Ka)', 1, 2) AS substr_result,
				REGEXP_INSTR('Kab', '(?<=\\\\Ka)') AS instr_result"
		);
		$this->assertEquals(
			array(
				(object) array(
					'replace_result'  => 'ab',
					'replace_after_k' => 'KaXb',
					'substr_result'   => null,
					'instr_result'    => '3',
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider regexpQuoteInCommentCases
	 */
	public function testRegexpEscapedKAfterQuoteInComment( $sql, $pattern ) {
		// The escaper reads a "\Q" in a comment as quoted text, so a later "\K" reaches
		// PCRE. A match that starts before the search is then an error, not an endless loop.
		$this->assertQueryError(
			'SELECT ' . sprintf( $sql, $this->engine->quote( $pattern ) ),
			"Invalid regular expression: $pattern."
		);
	}

	public static function regexpQuoteInCommentCases() {
		$comment  = '(?#\Q)(?<=\Ka)';
		$extended = "(?x)#\\Q\n(?<=\\Ka)";
		return array(
			'REGEXP_REPLACE, comment'          => array( "REGEXP_REPLACE('ab', %s, 'X')", $comment ),
			'REGEXP_REPLACE, extended comment' => array( "REGEXP_REPLACE('ab', %s, 'X')", $extended ),
			'REGEXP_SUBSTR, comment'           => array( "REGEXP_SUBSTR('ab', %s, 1, 2)", $comment ),
			'REGEXP_SUBSTR, extended comment'  => array( "REGEXP_SUBSTR('ab', %s, 1, 2)", $extended ),
			'REGEXP_INSTR, comment'            => array( "REGEXP_INSTR('ab', %s, 1, 2)", $comment ),
			'REGEXP_INSTR, extended comment'   => array( "REGEXP_INSTR('ab', %s, 1, 2)", $extended ),
		);
	}

	/**
	 * @dataProvider regexpHyphenAfterShorthandCases
	 */
	public function testRegexpHyphenAfterShorthand( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpHyphenAfterShorthandCases() {
		return array(
			'full email pattern'        => array( "REGEXP_LIKE('first.last-x@my-site.example.com', '^[\\\\w-\\\\.]+@([\\\\w-]+\\\\.)+[\\\\w-]{2,4}\$')", '1' ),
			'email pattern, operator'   => array( "'a@b.co' REGEXP '^[\\\\w-\\\\.]+@'", '1' ),
			'email pattern'             => array( "REGEXP_LIKE('foo-bar@example.com', '^[\\\\w-.]+@[\\\\w-]+\\\\.\\\\w+\$')", '1' ),
			'email, trailing hyphen'    => array( "REGEXP_LIKE('a.b@my-site.org', '^[\\\\w-.]+@[a-z0-9-]+\\\\.[a-z]+\$')", '1' ),
			'negated trailing hyphen'   => array( "REGEXP_LIKE('a-', '^[\\\\w-.][^a-z-]\$')", '0' ),
			'literal backslash and N'   => array( "REGEXP_LIKE('a\\\\N', '^[\\\\w-.]\\\\\\\\N\$')", '1' ),
			'noncapturing group'        => array( "REGEXP_LIKE('abc', '^(?:[\\\\w-.]+)\$')", '1' ),
			'escaped parentheses'       => array( "REGEXP_LIKE('(a)', '^\\\\([\\\\w-.]\\\\)\$')", '1' ),
			'anchors and tab escape'    => array( "REGEXP_LIKE('a\t', '\\\\A[\\\\w-.]\\\\t\\\\z')", '1' ),
			'exact count'               => array( "REGEXP_LIKE('a-', '^[\\\\w-.]{2}\$')", '1' ),
			'open count'                => array( "REGEXP_LIKE('a-.', '^[\\\\w-.]{2,}\$')", '1' ),
			'escaped braces'            => array( "REGEXP_LIKE('a{user}', '^[\\\\w-.]\\\\{user\\\\}\$')", '1' ),
			// PCRE matches ² with \w and excludes U+200C. ICU gives the opposite results.
			'superscript in slug'       => array( "REGEXP_LIKE('²', '^[\\\\w-.]+\$')", '1' ),
			'join control in slug'      => array( "REGEXP_LIKE('a\u{200C}b', '^[\\\\w-.]+\$')", '0' ),
			'slug pattern'              => array( "REGEXP_LIKE('a1', '^[a-z\\\\d-_]+\$')", '1' ),

			// A hyphen after a shorthand class matches itself.
			'\\d, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\d-x]\$')", '1' ),
			'\\d, shorthand'            => array( "REGEXP_LIKE('5', '^[\\\\d-x]\$')", '1' ),
			'\\d, last character'       => array( "REGEXP_LIKE('x', '^[\\\\d-x]\$')", '1' ),
			'\\d, past last character'  => array( "REGEXP_LIKE('y', '^[\\\\d-x]\$')", '0' ),
			'\\D, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\D-1]\$')", '1' ),
			'\\D, last character'       => array( "REGEXP_LIKE('1', '^[\\\\D-1]\$')", '1' ),
			'\\D, other digit'          => array( "REGEXP_LIKE('2', '^[\\\\D-1]\$')", '0' ),
			'\\s, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\s-x]\$')", '1' ),
			'\\s, other letter'         => array( "REGEXP_LIKE('a', '^[\\\\s-x]\$')", '0' ),
			'\\S, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\S-x]\$')", '1' ),
			'\\S, space'                => array( "REGEXP_LIKE(' ', '^[\\\\S-x]\$')", '0' ),
			'\\w, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\w-.]\$')", '1' ),
			'\\w, dot'                  => array( "REGEXP_LIKE('.', '^[\\\\w-.]\$')", '1' ),
			'\\W, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\W-x]\$')", '1' ),
			'\\W, other letter'         => array( "REGEXP_LIKE('y', '^[\\\\W-x]\$')", '0' ),
			'\\h, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\h-x]\$')", '1' ),
			'\\H, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\H-x]\$')", '1' ),
			'\\v, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\v-x]\$')", '1' ),
			'\\V, hyphen'               => array( "REGEXP_LIKE('-', '^[\\\\V-x]\$')", '1' ),
			'last in the set'           => array( "REGEXP_LIKE('-', '^[\\\\w-]\$')", '1' ),
			'before a shorthand'        => array( "REGEXP_LIKE('-', '^[\\\\w-\\\\d]\$')", '1' ),
			'before an escape, hyphen'  => array( "REGEXP_LIKE('-', '^[\\\\w-\\\\]]\$')", '1' ),
			'before an escape, bracket' => array( "REGEXP_LIKE(']', '^[\\\\w-\\\\]]\$')", '1' ),
			'before a range, hyphen'    => array( "REGEXP_LIKE('-', '^[\\\\d-a-c]\$')", '1' ),
			'before a range, in range'  => array( "REGEXP_LIKE('b', '^[\\\\d-a-c]\$')", '1' ),
			'before a range, past it'   => array( "REGEXP_LIKE('e', '^[\\\\d-a-c]\$')", '0' ),

			'outside of a set'          => array( "REGEXP_LIKE('1-2', '^\\\\d-\\\\d\$')", '1' ),
			'with a quantifier'         => array( "REGEXP_LIKE('1--', '^\\\\d-{2}\$')", '1' ),

			// An escaped character can start a range.
			'escaped backslash, range'  => array( "REGEXP_LIKE('a', '^[\\\\\\\\-a]\$')", '1' ),
			'escaped backslash, past'   => array( "REGEXP_LIKE('Z', '^[\\\\\\\\-a]\$')", '0' ),
			'control escape, range'     => array( "REGEXP_LIKE('a', '^[\\\\t-x]\$')", '1' ),
			'control backslash, range'  => array( "REGEXP_LIKE('m', '^[\\\\c\\\\d-z]\$')", '1' ),
			'control backslash, hyphen' => array( "REGEXP_LIKE('-', '^[\\\\c\\\\d-z]\$')", '0' ),
			'literal letter after it'   => array( "REGEXP_LIKE('\\\\d-x', '^\\\\\\\\d-x\$')", '1' ),
			'quoted shorthand'          => array( "REGEXP_LIKE('\\\\w-', '^\\\\Q\\\\w-\\\\E\$')", '1' ),
		);
	}

	/**
	 * @dataProvider regexpSetSyntaxAfterShorthandCases
	 */
	public function testRegexpSetSyntaxAfterShorthand( $subject, $pattern ) {
		// These patterns fall outside the hyphen rewrite.
		$sql = sprintf( 'SELECT REGEXP_LIKE(%s, %s) AS r', $this->engine->quote( $subject ), $this->engine->quote( $pattern ) );
		if ( PHP_VERSION_ID < 70300 ) {
			// PCRE 8 matches these subjects even when MySQL rejects the pattern or finds no match.
			$this->assertQuery( $sql );
			$this->assertSame( '1', $this->last_result[0]->r );
			return;
		}
		$this->assertQueryError( $sql, "Invalid regular expression: $pattern." );
	}

	public static function regexpSetSyntaxAfterShorthandCases() {
		return array(
			'trailing double hyphen'        => array( '-', '^[\w--]$' ),
			'set difference'                => array( '.', '^[\w--x]$' ),
			'nested set'                    => array( '5]', '^[\d-[5]]$' ),
			'hyphen before intersection'    => array( 'a', '^[\w-x&&\d]$' ),
			'hyphen after intersection'     => array( 'a', '^[\d&&\w-x]$' ),
			'hyphen in nested set'          => array( '-]', '^[a&&[\w-x]]$' ),
			'POSIX class intersection'      => array( 'a', '^[\d-x[:alpha:]&[:digit:]]$' ),
			'malformed count'               => array( 'a{user}', '^[\w-.]{user}$' ),
			'unclosed count'                => array( 'a{2', '^[\w-.]{2$' ),
			'counted lookahead'             => array( 'ax', '^[\w-.](?=x){2}x$' ),
			'Python-style named group'      => array( 'abc', '^(?P<slug>[\w-.]+)$' ),
			'PCRE ungreedy option'          => array( 'abc', '^(?U)[\w-.]+$' ),
			'count without minimum'         => array( 'a{,2}', '^[\w-.]{,2}$' ),
			// MySQL matches the literal # here. A raw # disables the rewrite.
			'raw hash'                      => array( '#a', '^#[\w-.]$' ),
			'hash inside extended comment'  => array( 'a-', '(?x)^[\w-.]{2}(?#a#)$' ),
			'bare named character escape'   => array( 'ab', '^[\w-.]\N$' ),
			'property after set'            => array( '-x', '^[\w-.]\p{Xan}$' ),
			'negated property before set'   => array( '!-', '^\P{Xan}[\w-.]$' ),
			'Unicode property intersection' => array( '5', '^[\w-.\p{L}&[:alpha:]]$' ),
			'extended mode, spaced hyphens' => array( '-', '(?x)^[\w- -a]$' ),
			'stray end quote'               => array( 'x-', '^\Ex[\w-.]$' ),
		);
	}

	/**
	 * @dataProvider regexpNegatedSetOfOneLetterCases
	 */
	public function testRegexpNegatedSetOfOneLetter( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpNegatedSetOfOneLetterCases() {
		return array(
			// Check the bytes so a partial UTF-8 character is visible on failure.
			'one match'          => array( "HEX(REGEXP_REPLACE('日本s', '[^s]', '-', 1, 1))", '2DE69CAC73' ),
			'all matches'        => array( "REGEXP_REPLACE('日本s', '[^s]', '-')", '--s' ),
			'REGEXP_SUBSTR'      => array( "REGEXP_SUBSTR('日本', '[^s]')", '日' ),
			'REGEXP_INSTR'       => array( "REGEXP_INSTR('s日', '[^s]', 1, 1, 1)", '3' ),
			'anchored'           => array( "REGEXP_LIKE('日', '^[^s]\$')", '1' ),
			'operator'           => array( "'日' REGEXP '^[^s]\$'", '1' ),
			// MySQL 8.4 rejects a binary pattern with a text subject.
			'binary, inline UTF' => array( "'日' REGEXP BINARY '(*UTF)(?i)^[^s]\$'", '1' ),
			'binary, byte mode'  => array( "'日' REGEXP BINARY '(?i)^[^s]\$'", '0' ),
			'punctuation'        => array( "REGEXP_REPLACE('日本,', '[^,]', '-')", '--,' ),
			'between characters' => array( "REGEXP_LIKE('a日b', 'a[^s]b')", '1' ),
			'with a count'       => array( "REGEXP_REPLACE('日本', '[^s]{2}', '-')", '-' ),
			'uppercase'          => array( "REGEXP_REPLACE('日S', '[^S]', '-')", '-S' ),
			'Greek letter'       => array( "REGEXP_REPLACE('日σ', '[^σ]', '-')", '-σ' ),
			'three-byte letter'  => array( "REGEXP_REPLACE('日ṡ', '[^ṡ]', '-')", '-ṡ' ),
			'other cases'        => array( "REGEXP_REPLACE('sSſx', '[^s]', '-')", 'sSſ-' ),
			'other cases, Greek' => array( "REGEXP_REPLACE('σςΣx', '[^σ]', '-')", 'σςΣ-' ),
			'case-sensitive'     => array( "REGEXP_REPLACE('sSx', '[^s]', '-', 1, 0, 'c')", 's--' ),
			'quoted'             => array( "REGEXP_LIKE('[^s]', '^\\\\Q[^s]\\\\E\$')", '1' ),
			'control then quote' => array( "REGEXP_LIKE('\x1C[^s]', '^\\\\c\\\\\\\\Q[^s]\\\\E\$')", '1' ),
			'extra quoted s'     => array( "REGEXP_LIKE('\x1C[^ss]', '^\\\\c\\\\\\\\Q[^s]\\\\E\$')", '0' ),
		);
	}

	/**
	 * @requires PHP >= 7.3
	 * @dataProvider regexpNegatedSetOnPcre2Cases
	 */
	public function testRegexpNegatedSetOnPcre2( $pattern, $match_type, $min_pcre_version = null ) {
		$quoted_pattern = $this->engine->quote( $pattern );
		$match_type     = $this->engine->quote( $match_type );
		$sql            = "SELECT HEX(REGEXP_SUBSTR('日', $quoted_pattern, 1, 1, $match_type)) AS r,
		                          REGEXP_REPLACE('日', $quoted_pattern, '-', 1, 1, $match_type) AS replaced";

		if ( null !== $min_pcre_version && version_compare( explode( ' ', PCRE_VERSION )[0], $min_pcre_version, '<' ) ) {
			$this->assertQueryError( $sql, "Invalid regular expression: $pattern." );
			return;
		}

		$this->assertQuery( $sql );
		$this->assertSame( 'E697A5', $this->last_result[0]->r );
		$this->assertSame( '-', $this->last_result[0]->replaced );
	}

	public static function regexpNegatedSetOnPcre2Cases() {
		return array(
			'empty quote before caret' => array( '[\Q\E^s]', '' ),
			'space before caret'       => array( '(?xx)[ ^s]', '' ),
			// PCRE ignores a stray "\E". MySQL 8.4 finds no match for these two patterns.
			'end quote before caret'   => array( '[\E^s]', '' ),
			'mixed before caret'       => array( "(?xx)[\\E \t\\Q\\E^s]", '' ),
			'quote inside a comment'   => array( "(?x)#\\Q\n[^s]", '' ),
			'hex escape'               => array( '[^\x73]', '' ),
			'range at a word boundary' => array( '[^s-s]\b', '' ),
			'combined inline options'  => array( '(?mi:[^s-s])', 'ic' ),
			'inline case folding'      => array( '(?i:[^s-s])', 'c' ),
			'case-sensitive multibyte' => array( '[^s]', 'c' ),
			// PCRE2 added this inline option reset in 10.32. MySQL 8.4 rejects it.
			'reset and enable folding' => array( '(?^i:[^s-s])', 'c', '10.32' ),
		);
	}

	/**
	 * @dataProvider regexpBigIntegerCases
	 */
	public function testRegexpBigIntegerOperands( $sql, $expected ) {
		$this->assertQuery( "SELECT $sql AS r" );
		$this->assertSame( $expected, $this->last_result[0]->r );
	}

	public static function regexpBigIntegerCases() {
		return array(
			// The smallest values that don't fit in 32 bits.
			'2^31, subject'        => array( "REGEXP_LIKE(2147483648, '^2147483648\$')", '1' ),
			'-2^31 - 1, subject'   => array( "REGEXP_LIKE(-2147483649, '^-2147483649\$')", '1' ),
			'largest BIGINT'       => array( "REGEXP_LIKE(9223372036854775807, '^9223372036854775807\$')", '1' ),

			'REGEXP_LIKE subject'  => array( "REGEXP_LIKE(9999999999, '^9')", '1' ),
			'REGEXP_LIKE pattern'  => array( "REGEXP_LIKE('9999999999', 9999999999)", '1' ),
			'REGEXP_SUBSTR'        => array( "REGEXP_SUBSTR(9999999999, '9+')", '9999999999' ),
			'REGEXP_SUBSTR regex'  => array( "REGEXP_SUBSTR('9999999999', 9999999999)", '9999999999' ),
			'REGEXP_INSTR'         => array( "REGEXP_INSTR(9999999999, '99', 1, 2)", '3' ),
			'REGEXP_INSTR pattern' => array( "REGEXP_INSTR('x9999999999', 9999999999)", '2' ),
			'REGEXP_REPLACE'       => array( "REGEXP_REPLACE(9999999999, '9', '1')", '1111111111' ),
			'REGEXP_REPLACE regex' => array( "REGEXP_REPLACE('9999999999', 9999999999, 'x')", 'x' ),
			'replacement'          => array( "REGEXP_REPLACE('a', 'a', 9999999999)", '9999999999' ),
			'operator subject'     => array( "9999999999 REGEXP '^9'", '1' ),
			'operator pattern'     => array( "'9999999999' REGEXP 9999999999", '1' ),
			'negated operator'     => array( "9999999999 NOT REGEXP '^9'", '0' ),
			'REGEXP BINARY'        => array( "9999999999 REGEXP BINARY '^9'", '1' ),
		);
	}

	public function testRegexpBigIntegerColumn() {
		$this->assertQuery( 'CREATE TABLE phones (id INT PRIMARY KEY, phone BIGINT)' );
		$this->assertQuery( 'INSERT INTO phones VALUES (1, 15551234567), (2, 42), (3, NULL)' );
		$this->assertQuery(
			"SELECT
				phone REGEXP '^1' AS operator_result,
				REGEXP_LIKE(phone, '^1') AS like_result,
				REGEXP_REPLACE(phone, '^1', '') AS replace_result,
				REGEXP_SUBSTR(phone, '^[0-9]{3}') AS substr_result,
				REGEXP_INSTR(phone, '4') AS instr_result
			FROM phones ORDER BY id"
		);
		$this->assertEquals(
			array(
				(object) array(
					'operator_result' => '1',
					'like_result'     => '1',
					'replace_result'  => '5551234567',
					'substr_result'   => '155',
					'instr_result'    => '8',
				),
				(object) array(
					'operator_result' => '0',
					'like_result'     => '0',
					'replace_result'  => '42',
					'substr_result'   => null,
					'instr_result'    => '1',
				),
				(object) array(
					'operator_result' => null,
					'like_result'     => null,
					'replace_result'  => null,
					'substr_result'   => null,
					'instr_result'    => null,
				),
			),
			$this->last_result
		);
	}

	public function testInsertDateNow() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', now());"
		);

		$this->assertQuery( 'SELECT YEAR(option_value) as y FROM _dates' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( gmdate( 'Y' ), $results[0]->y );
	}

	public function testUpdateWithLimit() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 00:00:45');"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-28 00:00:45');"
		);

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:48' WHERE option_name = 'first' ORDER BY option_name LIMIT 1;"
		);

		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first';" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second';" );

		$this->assertEquals( '2001-05-27 10:08:48', $result1[0]->option_value );
		$this->assertEquals( '2003-05-28 00:00:45', $result2[0]->option_value );

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:49' WHERE option_name = 'first';"
		);
		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first';" );
		$this->assertEquals( '2001-05-27 10:08:49', $result1[0]->option_value );

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-12 10:00:40' WHERE option_name in ( SELECT option_name from _dates );"
		);
		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first';" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second';" );
		$this->assertEquals( '2001-05-12 10:00:40', $result1[0]->option_value );
		$this->assertEquals( '2001-05-12 10:00:40', $result2[0]->option_value );
	}

	public function testUpdateWithLimitNoEndToken() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 00:00:45')"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-28 00:00:45')"
		);

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:48' WHERE option_name = 'first' ORDER BY option_name LIMIT 1"
		);
		$results = $this->last_result;

		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first'" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second'" );

		$this->assertEquals( '2001-05-27 10:08:48', $result1[0]->option_value );
		$this->assertEquals( '2003-05-28 00:00:45', $result2[0]->option_value );

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:49' WHERE option_name = 'first'"
		);
		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first'" );
		$this->assertEquals( '2001-05-27 10:08:49', $result1[0]->option_value );

		$this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-12 10:00:40' WHERE option_name in ( SELECT option_name from _dates )"
		);
		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first'" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second'" );
		$this->assertEquals( '2001-05-12 10:00:40', $result1[0]->option_value );
		$this->assertEquals( '2001-05-12 10:00:40', $result2[0]->option_value );
	}

	public function testUpdateWithoutWhereButWithSubSelect() {
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('User 0000019', '2025-10-29 13:57:21');"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-27 10:08:48');"
		);
		$return = $this->assertQuery(
			"UPDATE _dates SET option_value = (SELECT option_value from _options WHERE option_name = 'User 0000019')"
		);
		$this->assertSame( 2, $return, 'UPDATE query did not return 2 when two row were changed' );

		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first'" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second'" );
		$this->assertEquals( '2025-10-29 13:57:21', $result1[0]->option_value );
		$this->assertEquals( '2025-10-29 13:57:21', $result2[0]->option_value );
	}

	public function testUpdateWithoutWhereButWithLimit() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-27 10:08:48');"
		);
		$return = $this->assertQuery(
			"UPDATE _dates SET option_value = '2025-10-29 13:57:21' LIMIT 1"
		);
		$this->assertSame( 1, $return, 'UPDATE query did not return 2 when two row were changed' );

		$result1 = $this->query( "SELECT option_value FROM _dates WHERE option_name='first'" );
		$result2 = $this->query( "SELECT option_value FROM _dates WHERE option_name='second'" );
		$this->assertEquals( '2025-10-29 13:57:21', $result1[0]->option_value );
		$this->assertEquals( '2003-05-27 10:08:48', $result2[0]->option_value );
	}

	public function testDeleteWithLimit() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 00:00:45')"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-28 00:00:45')"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('third', '2003-05-29 00:00:45')"
		);

		// LIMIT only: only one row is removed even though WHERE matches every row.
		$result = $this->assertQuery( "DELETE FROM _dates WHERE option_name LIKE '%' LIMIT 1" );
		$this->assertSame( 1, $result );

		$rows = $this->query( 'SELECT option_name FROM _dates ORDER BY option_name' );
		$this->assertCount( 2, $rows );

		// ORDER BY + LIMIT: deletes the lexicographically-first remaining row.
		$result = $this->assertQuery( 'DELETE FROM _dates ORDER BY option_name ASC LIMIT 1' );
		$this->assertSame( 1, $result );

		$rows = $this->query( 'SELECT option_name FROM _dates' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'third', $rows[0]->option_name );
	}

	public function testDeleteWithoutWhereButWithLimit() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48')"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('second', '2003-05-27 10:08:48')"
		);

		$result = $this->assertQuery( 'DELETE FROM _dates LIMIT 1' );
		$this->assertSame( 1, $result );

		$rows = $this->query( 'SELECT option_name FROM _dates' );
		$this->assertCount( 1, $rows );
	}

	public function testDeleteWithAliasAndLimit() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('a', '2003-05-27 00:00:45')"
		);
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('b', '2003-05-28 00:00:45')"
		);

		$result = $this->assertQuery( "DELETE FROM _dates AS d WHERE d.option_name = 'a' LIMIT 1" );
		$this->assertSame( 1, $result );

		$rows = $this->query( 'SELECT option_name FROM _dates' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'b', $rows[0]->option_name );
	}

	public function testCharsetIntroducers(): void {
		$result = $this->assertQuery(
			"SELECT
				_binary 'abc' AS binary_string,
				HEX(_binary 'a\\0b') AS binary_nul,
				_utf8mb4 'abc' AS utf8mb4_string,
				_utf8mb4 'abc' = 'abc' AS utf8mb4_comparison,
				_utf8mb4 0x616263 AS utf8mb4_hex,
				HEX(_binary 0x00ff) AS binary_hex,
				_latin1 b'01100001' AS latin1_bits"
		);
		$this->assertEquals(
			array(
				(object) array(
					'binary_string'      => 'abc',
					'binary_nul'         => '610062',
					'utf8mb4_string'     => 'abc',
					'utf8mb4_comparison' => '1',
					'utf8mb4_hex'        => 'abc',
					'binary_hex'         => '00FF',
					'latin1_bits'        => 'a',
				),
			),
			$result
		);

		// A "_binary" string keeps all its bytes when saved to a binary column.
		$this->assertQuery( 'CREATE TABLE t (id INT, b BLOB, vb VARBINARY(10), s VARCHAR(10))' );
		$this->assertQuery( "INSERT INTO t VALUES (1, _binary '\\0', _binary 'a\\0b', _utf8mb4 'abc')" );
		$this->assertQuery( "INSERT INTO t VALUES (2, _binary '\x01', _binary '', _utf8mb4 '')" );
		$result = $this->assertQuery( 'SELECT id, HEX(b) AS b, HEX(vb) AS vb, s FROM t ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id' => '1',
					'b'  => '00',
					'vb' => '610062',
					's'  => 'abc',
				),
				(object) array(
					'id' => '2',
					'b'  => '01',
					'vb' => '',
					's'  => '',
				),
			),
			$result
		);
	}

	public function testRejectInvalidBytesInUtf8HexLiterals(): void {
		$result = $this->assertQuery( 'SELECT _utf8mb4 0xC3A9 AS utf8mb4, HEX(_binary 0xE9) AS bin, HEX(_latin1 0xE9) AS latin1' );
		$this->assertEquals(
			array(
				(object) array(
					'utf8mb4' => 'é',
					'bin'     => 'E9',
					'latin1'  => 'E9',
				),
			),
			$result
		);

		$this->assertQueryError(
			'SELECT _utf8mb4 0xE9',
			"SQLSTATE[HY000]: General error: 1300 Invalid utf8mb4 character string: 'E9'"
		);
		$this->assertQueryError(
			"SELECT _utf8mb4 b'0100000111101001010000100100001101000100'",
			"SQLSTATE[HY000]: General error: 1300 Invalid utf8mb4 character string: 'E94243'"
		);
		$this->assertQueryError(
			'SELECT _utf8 0xF09F9982',
			"SQLSTATE[HY000]: General error: 1300 Invalid utf8mb3 character string: 'F09F99'"
		);

		$exception = null;
		try {
			$this->query( 'SELECT _utf8mb4 0xE9' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertSame( array( 'HY000', 1300, "Invalid utf8mb4 character string: 'E9'" ), $exception->errorInfo );

		// Large literals are checked within the PCRE limits.
		$valid = str_repeat( "\xF0\x9F\x99\x82", 1000000 );
		$this->assertSame( $valid, $this->assertQuery( 'SELECT _utf8mb4 0x' . bin2hex( $valid ) . ' AS v' )[0]->v );
		$this->assertQueryError(
			'SELECT _utf8mb4 0x' . bin2hex( $valid ) . 'E9',
			"SQLSTATE[HY000]: General error: 1300 Invalid utf8mb4 character string: 'E9'"
		);
	}

	public function testTextLiteralColumnNamesSkipLeadingNonPrintableBytes(): void {
		$this->assertQuery( "SELECT ' a', '\\t\\nb c', '\\0 \\0d\\0e', ' ', _binary ' \x80f'" );
		$this->assertSame( array( 'a', 'b c', 'd', '', 'f' ), array_column( $this->getLastColumnMeta(), 'name' ) );

		$result = $this->assertQuery( "SELECT HEX(d.a) AS a FROM (SELECT _binary '\\0a' 'b') d" );
		$this->assertSame( '006162', $result[0]->a );
	}

	public function testAdjacentStringLiterals(): void {
		$result = $this->assertQuery( "SELECT 'a' 'b' 'c' AS plain, N'a' 'b' AS national, HEX(_binary 'a' '\\0') AS binary_string" );
		$this->assertEquals(
			array(
				(object) array(
					'plain'         => 'abc',
					'national'      => 'ab',
					'binary_string' => '6100',
				),
			),
			$result
		);

		// MySQL names the column after the first string, without its introducer.
		$this->assertQuery( "SELECT 'a' 'b', _utf8mb4 'c' 'd'" );
		$this->assertSame( array( 'a', 'c' ), array_column( $this->getLastColumnMeta(), 'name' ) );
		$result = $this->assertQuery( "SELECT a FROM (SELECT 'a' 'b') AS t" );
		$this->assertSame( 'ab', $result[0]->a );
	}

	public function testCastAsBinary() {
		// Use a confusing alias to make sure it replaces only the correct token
		$this->assertQuery( "SELECT CAST('ABC' AS BINARY) as `binary`" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'ABC', $results[0]->binary );
	}

	public function testBinaryOperator() {
		// Use a NOCASE column so plain "=" is case-insensitive. This makes the
		// BINARY operator's effect (forcing byte-by-byte comparison) visible.
		$this->assertQuery( 'CREATE TABLE t (name TEXT COLLATE NOCASE NOT NULL)' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('abc'), ('ABC')" );

		// Sanity: with NOCASE, plain "=" matches both rows.
		$result = $this->assertQuery( "SELECT name FROM t WHERE name = 'abc' ORDER BY name" );
		$this->assertCount( 2, $result );

		// "= BINARY 'x'" forces byte-by-byte equality.
		$result = $this->assertQuery( "SELECT name FROM t WHERE name = BINARY 'abc'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'abc', $result[0]->name );

		// "BINARY x = 'X'" is symmetric.
		$result = $this->assertQuery( "SELECT name FROM t WHERE BINARY name = 'ABC'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'ABC', $result[0]->name );

		// "ORDER BY BINARY" sorts by byte value ('ABC' before 'abc').
		$result = $this->assertQuery( 'SELECT name FROM t ORDER BY BINARY name' );
		$this->assertEquals( 'ABC', $result[0]->name );
		$this->assertEquals( 'abc', $result[1]->name );

		// CAST(expr AS BINARY) = expr
		$result = $this->assertQuery( "SELECT CAST('abc' AS BINARY) = 'abc' AS r" );
		$this->assertEquals( 1, $result[0]->r );

		// CONVERT(expr, BINARY) = expr
		$result = $this->assertQuery( "SELECT CONVERT('abc', BINARY) = 'abc' AS r" );
		$this->assertEquals( 1, $result[0]->r );

		// The "information_schema.TABLES.TABLE_NAME" column uses COLLATE NOCASE.
		// Let's verify that the BINARY override works for this scenario as well.
		$this->assertQuery( 'CREATE TABLE CaseSensitive (id INT)' );

		$result = $this->assertQuery( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME = 'casesensitive'" );
		$this->assertCount( 1, $result );

		$result = $this->assertQuery( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME = BINARY 'casesensitive'" );
		$this->assertCount( 0, $result );

		$result = $this->assertQuery( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_NAME = BINARY 'CaseSensitive'" );
		$this->assertCount( 1, $result );
	}

	public function testSelectFromDual() {
		$result = $this->assertQuery(
			'SELECT 1 as output FROM DUAL'
		);
		$this->assertEquals( 1, $result[0]->output );
	}

	public function testShowCreateTableNotFound() {
		$this->assertQuery(
			'SHOW CREATE TABLE _no_such_table;'
		);
		$results = $this->last_result;
		$this->assertCount( 0, $results );
	}

	public function testShowCreateTable1() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name VARCHAR(255) default '',
				option_value TEXT NOT NULL,
				UNIQUE KEY option_name (option_name),
				KEY composite (option_name, option_value)
			);"
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			"CREATE TABLE `_tmp_table` (
  `ID` bigint NOT NULL AUTO_INCREMENT,
  `option_name` varchar(255) DEFAULT '',
  `option_value` text NOT NULL,
  PRIMARY KEY (`ID`),
  UNIQUE KEY `option_name` (`option_name`),
  KEY `composite` (`option_name`, `option_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableQuoted() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name VARCHAR(255) default '',
				option_value TEXT NOT NULL,
				UNIQUE KEY option_name (option_name),
				KEY composite (option_name, option_value)
			);"
		);

		$this->assertQuery(
			'SHOW CREATE TABLE `_tmp_table`;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			"CREATE TABLE `_tmp_table` (
  `ID` bigint NOT NULL AUTO_INCREMENT,
  `option_name` varchar(255) DEFAULT '',
  `option_value` text NOT NULL,
  PRIMARY KEY (`ID`),
  UNIQUE KEY `option_name` (`option_name`),
  KEY `composite` (`option_name`, `option_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableSimpleTable() {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				ID BIGINT NOT NULL
			);'
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			'CREATE TABLE `_tmp_table` (
  `ID` bigint NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableWithAlterAndCreateIndex() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
					ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name VARCHAR(255) default '',
					option_value TEXT NOT NULL
				);"
		);

		$this->assertQuery(
			'ALTER TABLE _tmp_table CHANGE COLUMN option_name option_name SMALLINT NOT NULL default 14'
		);

		$this->assertQuery(
			'ALTER TABLE _tmp_table ADD INDEX option_name (option_name);'
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			'CREATE TABLE `_tmp_table` (
  `ID` bigint NOT NULL AUTO_INCREMENT,
  `option_name` smallint NOT NULL DEFAULT \'14\',
  `option_value` text NOT NULL,
  PRIMARY KEY (`ID`),
  KEY `option_name` (`option_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableWithComments(): void {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				id INT NOT NULL COMMENT 'Column 1 comment',
				name VARCHAR(255) NULL DEFAULT 'test' COMMENT 'Column 2 comment',
				special_chars_1 TEXT NOT NULL COMMENT '\'',
				special_chars_2 TEXT NOT NULL COMMENT '''',
				special_chars_3 TEXT NOT NULL COMMENT '\"',
				special_chars_4 TEXT NOT NULL COMMENT '\\\"',
				special_chars_5 TEXT NOT NULL COMMENT '`',
				special_chars_6 TEXT NOT NULL COMMENT '\0',
				special_chars_7 TEXT NOT NULL COMMENT '\n',
				special_chars_8 TEXT NOT NULL COMMENT '\r',
				special_chars_9 TEXT NOT NULL COMMENT '\t',
				special_chars_10 TEXT NOT NULL COMMENT '\032',
				special_chars_11 TEXT NOT NULL COMMENT '\\\\',
				special_chars_12 TEXT NOT NULL COMMENT '🙂',
				special_chars_13 TEXT NOT NULL COMMENT '\🙂',
				INDEX idx_id (id) COMMENT 'Index comment'
			) COMMENT='Table comment'"
		);

		$results = $this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_table` (',
					"  `id` int NOT NULL COMMENT 'Column 1 comment',",
					"  `name` varchar(255) DEFAULT 'test' COMMENT 'Column 2 comment',",
					"  `special_chars_1` text NOT NULL COMMENT '''',",
					"  `special_chars_2` text NOT NULL COMMENT '''',",
					"  `special_chars_3` text NOT NULL COMMENT '\"',",
					"  `special_chars_4` text NOT NULL COMMENT '\"',",
					"  `special_chars_5` text NOT NULL COMMENT '`',",
					"  `special_chars_6` text NOT NULL COMMENT '\\0',",
					"  `special_chars_7` text NOT NULL COMMENT '\\n',",
					"  `special_chars_8` text NOT NULL COMMENT '\\r',",
					"  `special_chars_9` text NOT NULL COMMENT '	',",
					"  `special_chars_10` text NOT NULL COMMENT '" . chr( 26 ) . "',",
					"  `special_chars_11` text NOT NULL COMMENT '\\\\',",
					"  `special_chars_12` text NOT NULL COMMENT '🙂',",
					"  `special_chars_13` text NOT NULL COMMENT '🙂',",
					"  KEY `idx_id` (`id`) COMMENT 'Index comment'",
					") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Table comment'",
				)
			),
			$results[0]->{'Create Table'}
		);
	}

	public function testCreateTablesWithIdenticalIndexNames() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table_a (
					ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name VARCHAR(255) default '',
					option_value TEXT NOT NULL,
					KEY `option_name` (`option_name`),
					KEY `double__underscores` (`option_name`, `ID`)
				);"
		);

		$this->assertQuery(
			"CREATE TABLE _tmp_table_b (
					ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name VARCHAR(255) default '',
					option_value TEXT NOT NULL,
					KEY `option_name` (`option_name`),
					KEY `double__underscores` (`option_name`, `ID`)
				);"
		);
	}

	public function testShowCreateTablePreservesDoubleUnderscoreKeyNames() {
		$this->assertQuery(
			"CREATE TABLE _tmp__table (
					ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
					option_name VARCHAR(255) default '',
					option_value TEXT NOT NULL,
					KEY `option_name` (`option_name`),
					KEY `double__underscores` (`option_name`, `ID`)
				);"
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp__table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			'CREATE TABLE `_tmp__table` (
  `ID` bigint NOT NULL AUTO_INCREMENT,
  `option_name` varchar(255) DEFAULT \'\',
  `option_value` text NOT NULL,
  PRIMARY KEY (`ID`),
  KEY `option_name` (`option_name`),
  KEY `double__underscores` (`option_name`, `ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableWithPrimaryKeyColumnsReverseOrdered() {
		$this->assertQuery(
			'CREATE TABLE `_tmp_table` (
				`ID_A` BIGINT NOT NULL,
				`ID_B` BIGINT NOT NULL,
				`ID_C` BIGINT NOT NULL,
				PRIMARY KEY (`ID_B`, `ID_A`, `ID_C`)
			);'
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			'CREATE TABLE `_tmp_table` (
  `ID_A` bigint NOT NULL,
  `ID_B` bigint NOT NULL,
  `ID_C` bigint NOT NULL,
  PRIMARY KEY (`ID_B`, `ID_A`, `ID_C`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTableWithColumnKeys() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
	`ID` bigint PRIMARY KEY AUTO_INCREMENT NOT NULL,
	`option_name` varchar(255) DEFAULT '',
	`option_value` text NOT NULL DEFAULT '',
	KEY _tmp_table__composite (option_name, option_value),
	UNIQUE KEY _tmp_table__option_name (option_name) );"
		);
	}

	public function testShowCreateTableWithDefaultValues(): void {
		$this->assertQuery(
			"CREATE TABLE _tmp__table (
				ID BIGINT PRIMARY KEY AUTO_INCREMENT NOT NULL,
				no_default VARCHAR(255),
				default_zero INT DEFAULT 0,
				default_true INT DEFAULT TRUE,
				default_false INT DEFAULT FALSE,
				default_empty_string VARCHAR(255) DEFAULT '',
				special_chars_1 TEXT NOT NULL COMMENT '\'',
				special_chars_2 TEXT NOT NULL COMMENT '''',
				special_chars_3 TEXT NOT NULL COMMENT '\"',
				special_chars_4 TEXT NOT NULL COMMENT '\\\"',
				special_chars_5 TEXT NOT NULL COMMENT '`',
				special_chars_6 TEXT NOT NULL COMMENT '\0',
				special_chars_7 TEXT NOT NULL COMMENT '\n',
				special_chars_8 TEXT NOT NULL COMMENT '\r',
				special_chars_9 TEXT NOT NULL COMMENT '\t',
				special_chars_10 TEXT NOT NULL COMMENT '\032',
				special_chars_11 TEXT NOT NULL COMMENT '\\\\',
				special_chars_12 TEXT NOT NULL COMMENT '🙂',
				special_chars_13 TEXT NOT NULL COMMENT '\🙂'
			)"
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp__table;'
		);
		$results = $this->last_result;
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp__table` (',
					'  `ID` bigint NOT NULL AUTO_INCREMENT,',
					'  `no_default` varchar(255) DEFAULT NULL,',
					"  `default_zero` int DEFAULT '0',",
					"  `default_true` int DEFAULT '1',",
					"  `default_false` int DEFAULT '0',",
					"  `default_empty_string` varchar(255) DEFAULT '',",
					"  `special_chars_1` text NOT NULL COMMENT '''',",
					"  `special_chars_2` text NOT NULL COMMENT '''',",
					"  `special_chars_3` text NOT NULL COMMENT '\"',",
					"  `special_chars_4` text NOT NULL COMMENT '\"',",
					"  `special_chars_5` text NOT NULL COMMENT '`',",
					"  `special_chars_6` text NOT NULL COMMENT '\\0',",
					"  `special_chars_7` text NOT NULL COMMENT '\\n',",
					"  `special_chars_8` text NOT NULL COMMENT '\\r',",
					"  `special_chars_9` text NOT NULL COMMENT '	',",
					"  `special_chars_10` text NOT NULL COMMENT '" . chr( 26 ) . "',",
					"  `special_chars_11` text NOT NULL COMMENT '\\\\',",
					"  `special_chars_12` text NOT NULL COMMENT '🙂',",
					"  `special_chars_13` text NOT NULL COMMENT '🙂',",
					'  PRIMARY KEY (`ID`)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$results[0]->{'Create Table'}
		);
	}

	/**
	 * @dataProvider data_binary_column_defaults
	 */
	public function testBinaryColumnDefaults(
		string $column_type,
		string $default_value,
		string $expected_create_default,
		string $expected_information_schema_default,
		string $expected_value
	): void {
		$this->assertQuery( "CREATE TABLE t (id INT PRIMARY KEY, v $column_type NOT NULL DEFAULT $default_value)" );

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString(
			"`v` $column_type NOT NULL DEFAULT $expected_create_default,",
			$this->last_result[0]->{'Create Table'}
		);

		$this->assertQuery( "SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE table_name = 't' AND column_name = 'v'" );
		$this->assertSame( $expected_information_schema_default, $this->last_result[0]->COLUMN_DEFAULT );

		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( "INSERT INTO t VALUES (2, 'z')" );
		$this->assertQuery( 'UPDATE t SET v = DEFAULT WHERE id = 2' );
		$this->assertQuery( 'SELECT HEX(v) AS v FROM t ORDER BY id' );
		$this->assertSame(
			array( $expected_value, $expected_value ),
			array_column( $this->last_result, 'v' )
		);
	}

	public static function data_binary_column_defaults(): array {
		return array(
			'hex number'         => array( 'varbinary(4)', '0xDEADBEEF', '0xDEADBEEF', '0xDEADBEEF', 'DEADBEEF' ),
			'hex string'         => array( 'varbinary(4)', "x'deadbeef'", '0xDEADBEEF', '0xDEADBEEF', 'DEADBEEF' ),
			'uppercase string'   => array( 'varbinary(4)', "X'deadbeef'", '0xDEADBEEF', '0xDEADBEEF', 'DEADBEEF' ),
			'odd-length hex'     => array( 'varbinary(4)', '0xa', "'\\n'", '0x0A', '0A' ),
			'bit string'         => array( 'varbinary(4)', "b'01000001'", "'A'", '0x41', '41' ),
			'bit number'         => array( 'varbinary(4)', '0b01000001', "'A'", '0x41', '41' ),
			'zero bytes'         => array( 'binary(2)', "x'0000'", "'\\0\\0'", '0x0000', '0000' ),
			'escaped zero bytes' => array( 'binary(2)', "'\\0\\0'", "'\\0\\0'", '0x0000', '0000' ),
			'3-byte utf-8'       => array( 'varbinary(4)', '0xE282AC', "'€'", '0xE282AC', 'E282AC' ),
			'4-byte utf-8'       => array( 'varbinary(4)', '0xF09F9880', '0xF09F9880', '0xF09F9880', 'F09F9880' ),
			'text'               => array( 'varbinary(4)', "'F'", "'F'", '0x46', '46' ),
			'quoted text'        => array( 'varbinary(4)', "'it''s'", "'it''s'", '0x69742773', '69742773' ),
			'empty text'         => array( 'varbinary(4)', "''", "''", '', '' ),
			'text like a number' => array( 'varbinary(4)', "'0x41'", "'0x41'", '0x30783431', '30783431' ),
			'text like a string' => array( 'varbinary(8)', "'x''41'''", "'x''41'''", '0x7827343127', '7827343127' ),
			'binary introducer'  => array( 'varbinary(4)', "_binary'abc'", "'abc'", '0x616263', '616263' ),
			'charset introducer' => array( 'varbinary(4)', "_utf8mb4'abc'", "'abc'", '0x616263', '616263' ),
			'hex introducer'     => array( 'varbinary(4)', '_binary 0x616263', "'abc'", '0x616263', '616263' ),
			'national string'    => array( 'varbinary(4)', "N'abc'", "'abc'", '0x616263', '616263' ),
			'national quoted'    => array( 'varbinary(4)', "n'it''s'", "'it''s'", '0x69742773', '69742773' ),
			'number'             => array( 'varbinary(4)', '5', "'5'", '0x35', '35' ),
			'negative number'    => array( 'varbinary(4)', '-5', "'-5'", '0x2D35', '2D35' ),
			'true'               => array( 'varbinary(4)', 'TRUE', "'1'", '0x31', '31' ),
			'false'              => array( 'varbinary(4)', 'FALSE', "'0'", '0x30', '30' ),
		);
	}

	public function testBinaryColumnSetDefault(): void {
		$this->assertQuery( "CREATE TABLE t (id INT PRIMARY KEY, v VARBINARY(4) NOT NULL DEFAULT 'a')" );

		$this->assertQuery( 'ALTER TABLE t ALTER COLUMN v SET DEFAULT 0xDEADBEEF' );

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString(
			'`v` varbinary(4) NOT NULL DEFAULT 0xDEADBEEF,',
			$this->last_result[0]->{'Create Table'}
		);
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( 'SELECT HEX(v) AS v FROM t' );
		$this->assertSame( 'DEADBEEF', $this->last_result[0]->v );
	}

	/**
	 * @dataProvider data_binary_column_generated_defaults
	 */
	public function testBinaryColumnGeneratedDefaults( string $column_type, string $default_value, string $expected_value ): void {
		$this->assertQuery( "CREATE TABLE t (id INT PRIMARY KEY, v $column_type NOT NULL DEFAULT $default_value)" );

		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );

		$this->assertQuery( 'SELECT HEX(v) AS v FROM t' );
		$this->assertSame( $expected_value, $this->last_result[0]->v );
	}

	public static function data_binary_column_generated_defaults(): array {
		return array(
			'varbinary text' => array( 'varbinary(4)', "('abc')", '616263' ),
			'binary text'    => array( 'binary(3)', "('abc')", '616263' ),
			'blob text'      => array( 'blob', "('abc')", '616263' ),
			'national text'  => array( 'varbinary(4)', "(N'abc')", '616263' ),
			'hex'            => array( 'varbinary(4)', '(0x616263)', '616263' ),
			'function'       => array( 'longblob', "(CONCAT('a', 'bc'))", '616263' ),
			'number'         => array( 'varbinary(4)', '(1 + 1)', '32' ),
		);
	}

	public function testTextColumnDefaultsWithPrefixes(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				id INT PRIMARY KEY,
				a VARCHAR(8) NOT NULL DEFAULT _utf8mb4'abc',
				b VARCHAR(8) NOT NULL DEFAULT N'it''s'
			)"
		);

		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );

		$this->assertQuery( 'SELECT a, b FROM t' );
		$this->assertSame( 'abc', $this->last_result[0]->a );
		$this->assertSame( "it's", $this->last_result[0]->b );
	}

	/**
	 * Older versions stored most BINARY and VARBINARY defaults as written.
	 *
	 * @dataProvider data_binary_column_defaults_from_older_versions
	 */
	public function testBinaryColumnDefaultsFromOlderVersions(
		string $stored_default,
		string $expected_create_default,
		string $expected_value
	): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, v VARBINARY(16) NOT NULL)' );
		$statement = $this->sqlite->prepare(
			"UPDATE _wp_sqlite_mysql_information_schema_columns SET COLUMN_DEFAULT = ? WHERE TABLE_NAME = 't' AND COLUMN_NAME = 'v'"
		);
		$statement->execute( array( $stored_default ) );

		// The driver upgrade migrates the default and recreates the table.
		$this->reconnectAfterDriverUpgrade();

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString(
			"`v` varbinary(16) NOT NULL DEFAULT $expected_create_default,",
			$this->last_result[0]->{'Create Table'}
		);
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( 'SELECT HEX(v) AS v FROM t' );
		$this->assertSame( $expected_value, $this->last_result[0]->v );
	}

	public static function data_binary_column_defaults_from_older_versions(): array {
		return array(
			'hex string'           => array( "x'00000000000000000000000000000000'", "'\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0\\0'", '00000000000000000000000000000000' ),
			'uppercase hex string' => array( "X'DEADBEEF'", '0xDEADBEEF', 'DEADBEEF' ),
			'hex number'           => array( '0xdeadbeef', '0xDEADBEEF', 'DEADBEEF' ),
			'bit string'           => array( "b'01000001'", "'A'", '41' ),
			'bit number'           => array( '0b01000001', "'A'", '41' ),
			'zero bytes'           => array( "\0\0", "'\\0\\0'", '0000' ),
			'text'                 => array( 'abcd', "'abcd'", '61626364' ),
			'empty text'           => array( '', "''", '' ),
		);
	}

	public function testConfigurationMigratesBinaryDefaultsFromOlderVersions(): void {
		$this->createBinaryDefaultTablesFromOlderVersion();
		$this->assertQuery( "CREATE TABLE t_current (id INT PRIMARY KEY, v VARBINARY(4) NOT NULL DEFAULT 0x41, w BLOB DEFAULT ('abc'))" );
		$tables_query = "SELECT name, sql FROM sqlite_master WHERE name IN ('t', 't_expression', 't_current') ORDER BY name";
		$tables       = $this->sqlite->query( $tables_query )->fetchAll( PDO::FETCH_KEY_PAIR );

		// STRICT tables reject the TEXT defaults of older versions.
		$is_legacy_sqlite = version_compare( $this->engine->get_sqlite_version(), WP_MySQL_On_SQLite::MINIMUM_SQLITE_VERSION, '<' );
		if ( ! $is_legacy_sqlite ) {
			$this->assertQueryError(
				'INSERT INTO t (id) VALUES (1)',
				'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store TEXT value in BLOB column t.hex_string'
			);
		}

		$this->reconnectAfterDriverUpgrade();

		$this->assertQuery( "SELECT COLUMN_NAME, COLUMN_DEFAULT FROM information_schema.columns WHERE table_name = 't' ORDER BY ordinal_position" );
		$this->assertSame(
			array(
				'id'         => null,
				'hex_string' => '0x0000',
				'hex_number' => '0xDEADBEEF',
				'bit_string' => '0x41',
				'plain_text' => '0x61626364',
				'empty_text' => '',
				'expression' => "'abc'",
			),
			array_column( $this->last_result, 'COLUMN_DEFAULT', 'COLUMN_NAME' )
		);

		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t_expression (id) VALUES (1)' );
		$this->assertQuery( 'SELECT HEX(hex_string) AS a, HEX(hex_number) AS b, HEX(bit_string) AS c, HEX(plain_text) AS d, HEX(empty_text) AS e, HEX(expression) AS f FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'a' => '0000',
					'b' => 'DEADBEEF',
					'c' => '41',
					'd' => '61626364',
					'e' => '',
					'f' => '616263',
				),
			),
			$this->last_result
		);
		$this->assertQuery( 'SELECT HEX(expression) AS expression FROM t_expression' );
		$this->assertSame( '616263', $this->last_result[0]->expression );

		// A table from the current version isn't recreated.
		$migrated_tables = $this->sqlite->query( $tables_query )->fetchAll( PDO::FETCH_KEY_PAIR );
		$this->assertSame( $tables['t_current'], $migrated_tables['t_current'] );

		// Configuring the database again changes nothing.
		$this->reconnectAfterDriverUpgrade();
		$this->assertSame( $migrated_tables, $this->sqlite->query( $tables_query )->fetchAll( PDO::FETCH_KEY_PAIR ) );
	}

	/**
	 * @dataProvider data_binary_default_migration_driver_versions
	 */
	public function testConfigurationMigratesBinaryDefaultsOnlyForOlderDriverVersions( string $saved_version, string $expected_default ): void {
		$this->createBinaryDefaultTablesFromOlderVersion();

		// Configure the database as if it was last configured by the given driver version.
		$this->sqlite->exec(
			sprintf(
				"UPDATE %s SET value = '%s' WHERE name = '%s'",
				WP_MySQL_On_SQLite::GLOBAL_VARIABLES_TABLE_NAME,
				$saved_version,
				WP_MySQL_On_SQLite::DRIVER_VERSION_VARIABLE_NAME
			)
		);
		$configurator = new WP_SQLite_Configurator(
			$this->engine,
			new WP_SQLite_Information_Schema_Builder(
				WP_MySQL_On_SQLite::RESERVED_PREFIX,
				$this->engine->get_connection(),
				WP_MySQL_On_SQLite::DEFAULT_MYSQL_VERSION
			)
		);
		$configurator->configure_database();

		$this->assertQuery( "SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE table_name = 't' AND column_name = 'hex_number'" );
		$this->assertSame( $expected_default, $this->last_result[0]->COLUMN_DEFAULT );
	}

	public static function data_binary_default_migration_driver_versions(): array {
		return array(
			'migrated from 3.1.2'     => array( '3.1.2', '0xDEADBEEF' ),
			'not migrated from 3.1.3' => array( '3.1.3', '0xdeadbeef' ),
		);
	}

	public function testShowCreateTableWithBitDefaultValues(): void {
		$this->assertQuery(
			"CREATE TABLE _tmp_bit_defaults (
				id INT DEFAULT 0,
				empty_string BIT(1) DEFAULT '',
				quoted_zero BIT(1) DEFAULT '0',
				integer_five BIT(4) DEFAULT 5,
				signed_five BIT(4) DEFAULT +5,
				bit_literal_five BIT(4) DEFAULT b'0101',
				binary_number_five BIT(4) DEFAULT 0b0101,
				hex_literal_five BIT(4) DEFAULT x'05',
				hex_number_five BIT(4) DEFAULT 0x05,
				true_literal BIT(4) DEFAULT TRUE,
				false_literal BIT(4) DEFAULT FALSE
			)"
		);

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_bit_defaults;' );
		$results      = $this->last_result;
		$create_table = $results[0]->{'Create Table'};
		$this->assertStringContainsString( "`empty_string` bit(1) DEFAULT b'0'", $create_table );
		$this->assertStringContainsString( "`quoted_zero` bit(1) DEFAULT b'0'", $create_table );
		$this->assertStringContainsString( "`integer_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`signed_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`bit_literal_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`binary_number_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`hex_literal_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`hex_number_five` bit(4) DEFAULT b'101'", $create_table );
		$this->assertStringContainsString( "`true_literal` bit(4) DEFAULT b'1'", $create_table );
		$this->assertStringContainsString( "`false_literal` bit(4) DEFAULT b'0'", $create_table );

		$this->assertQuery( 'INSERT INTO _tmp_bit_defaults (id) VALUES (1)' );
		$this->assertQuery( 'SELECT * FROM _tmp_bit_defaults' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'id'                 => '1',
					'empty_string'       => '0',
					'quoted_zero'        => '0',
					'integer_five'       => '5',
					'signed_five'        => '5',
					'bit_literal_five'   => '5',
					'binary_number_five' => '5',
					'hex_literal_five'   => '5',
					'hex_number_five'    => '5',
					'true_literal'       => '1',
					'false_literal'      => '0',
				),
			),
			$results
		);
	}

	public function testShowCreateTableWithLargeBitDefaultValues(): void {
		// Values of 64 bits don't fit into an integer.
		$bits_63 = str_repeat( '1', 63 );
		$bits_64 = str_repeat( '1', 64 );
		$this->assertQuery(
			"CREATE TABLE _tmp_bit_defaults (
				id INT DEFAULT 0,
				bit_literal_63_bits BIT(64) DEFAULT b'$bits_63',
				hex_number_63_bits BIT(64) DEFAULT 0x7FFFFFFFFFFFFFFF,
				bit_literal_64_bits BIT(64) DEFAULT b'$bits_64',
				binary_number_64_bits BIT(64) DEFAULT 0b$bits_64,
				hex_literal_64_bits BIT(64) DEFAULT x'FFFFFFFFFFFFFFFF',
				hex_number_64_bits BIT(64) DEFAULT 0xFFFFFFFFFFFFFFFF,
				hex_number_odd_length BIT(16) DEFAULT 0xABC
			)"
		);

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_bit_defaults;' );
		$results      = $this->last_result;
		$create_table = $results[0]->{'Create Table'};
		$this->assertStringContainsString( "`bit_literal_63_bits` bit(64) DEFAULT b'$bits_63',", $create_table );
		$this->assertStringContainsString( "`hex_number_63_bits` bit(64) DEFAULT b'$bits_63',", $create_table );
		$this->assertStringContainsString( "`bit_literal_64_bits` bit(64) DEFAULT b'$bits_64',", $create_table );
		$this->assertStringContainsString( "`binary_number_64_bits` bit(64) DEFAULT b'$bits_64',", $create_table );
		$this->assertStringContainsString( "`hex_literal_64_bits` bit(64) DEFAULT b'$bits_64',", $create_table );
		$this->assertStringContainsString( "`hex_number_64_bits` bit(64) DEFAULT b'$bits_64',", $create_table );
		$this->assertStringContainsString( "`hex_number_odd_length` bit(16) DEFAULT b'101010111100'", $create_table );
	}

	public function testLongBitLiterals(): void {
		$bits_64 = str_repeat( '1', 64 );
		$bits_72 = '10000001' . str_repeat( '0', 56 ) . '00000001';
		$this->assertQuery( "SELECT HEX(b'$bits_64') AS bits_64, HEX(0b$bits_72) AS bits_72, HEX(b'') AS no_bits" );
		$this->assertEquals(
			array(
				(object) array(
					'bits_64' => 'FFFFFFFFFFFFFFFF',
					'bits_72' => '810000000000000001',
					'no_bits' => '',
				),
			),
			$this->last_result
		);
	}

	/**
	 * @dataProvider invalidBitDefaultQueries
	 */
	public function testRejectsInvalidBitDefaultValues( string $query, string $column_name ): void {
		$this->assertQuery( 'CREATE TABLE _tmp_invalid_bit_default (id INT, injected BIT(1))' );

		$exception = null;
		try {
			$this->query( $query );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$driver_message = sprintf( "Invalid default value for '%s'", $column_name );
		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame(
			'SQLSTATE[42000]: Syntax error or access violation: 1067 ' . $driver_message,
			$exception->getMessage()
		);
		$this->assertSame( '42000', $exception->getCode() );
		$this->assertSame( array( '42000', 1067, $driver_message ), $exception->errorInfo );
	}

	public static function invalidBitDefaultQueries(): array {
		$payload = "0,\n  PRIMARY KEY (`id`)\n); DROP TABLE users; --";

		return array(
			'CREATE TABLE'       => array(
				"CREATE TABLE _tmp_created_invalid_bit_default (injected BIT(1) DEFAULT '$payload')",
				'injected',
			),
			'ALTER TABLE ADD'    => array(
				"ALTER TABLE _tmp_invalid_bit_default ADD COLUMN injected_2 BIT(1) DEFAULT '$payload'",
				'injected_2',
			),
			'ALTER TABLE MODIFY' => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT '$payload'",
				'injected',
			),
			'ALTER COLUMN'       => array(
				"ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT '$payload'",
				'injected',
			),
			'bit-like string'    => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT 'b''0''; DROP TABLE users; -- '",
				'injected',
			),
			'0b-like string'     => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT '0b0''; DROP TABLE users; -- '",
				'injected',
			),
			'hex-like string'    => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT 'x''05''; DROP TABLE users; -- '",
				'injected',
			),
			'0x-like string'     => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT '0x05; DROP TABLE users; -- '",
				'injected',
			),
			'negative number'    => array(
				'ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT -1',
				'injected',
			),
			'negative string'    => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT '-1'",
				'injected',
			),
			'negative SET'       => array(
				'ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT -1',
				'injected',
			),
			'CREATE fraction'    => array(
				'CREATE TABLE _tmp_created_invalid_bit_default (injected BIT(1) DEFAULT -0.1)',
				'injected',
			),
			'ADD fraction'       => array(
				'ALTER TABLE _tmp_invalid_bit_default ADD COLUMN injected_2 BIT(1) DEFAULT -0.1',
				'injected_2',
			),
			'negative fraction'  => array(
				'ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT -0.1',
				'injected',
			),
			'fraction string'    => array(
				"ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(1) DEFAULT '-0.1'",
				'injected',
			),
			'fraction SET'       => array(
				'ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT -0.1',
				'injected',
			),
			'SET fraction text'  => array(
				"ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT '-0.1'",
				'injected',
			),
			'CREATE too wide'    => array(
				"CREATE TABLE _tmp_created_invalid_bit_default (injected BIT(8) DEFAULT b'111111111')",
				'injected',
			),
			'CREATE no width'    => array(
				"CREATE TABLE _tmp_created_invalid_bit_default (injected BIT DEFAULT b'10')",
				'injected',
			),
			'ADD too wide'       => array(
				"ALTER TABLE _tmp_invalid_bit_default ADD COLUMN injected_2 BIT(8) DEFAULT b'111111111'",
				'injected_2',
			),
			'MODIFY too wide'    => array(
				'ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(8) DEFAULT 0x01FF',
				'injected',
			),
			'CHANGE too wide'    => array(
				'ALTER TABLE _tmp_invalid_bit_default CHANGE COLUMN injected injected_2 BIT(8) DEFAULT 0b111111111',
				'injected_2',
			),
			'SET too wide'       => array(
				"ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT b'10'",
				'injected',
			),
			'SET (too wide)'     => array(
				"ALTER TABLE _tmp_invalid_bit_default ALTER COLUMN injected SET DEFAULT (b'10')",
				'injected',
			),
			'too large number'   => array(
				'ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(8) DEFAULT 256',
				'injected',
			),
			'64 bits in BIT(63)' => array(
				sprintf( "ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(63) DEFAULT b'%s'", str_repeat( '1', 64 ) ),
				'injected',
			),
			'65 bits in BIT(64)' => array(
				sprintf( "ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(64) DEFAULT b'1%s'", str_repeat( '0', 64 ) ),
				'injected',
			),
			'9 bytes in BIT(64)' => array(
				'ALTER TABLE _tmp_invalid_bit_default MODIFY COLUMN injected BIT(64) DEFAULT 0x01FFFFFFFFFFFFFFFF',
				'injected',
			),
		);
	}

	public function testBitDefaultValuesOfFullColumnWidth(): void {
		$bits_64 = str_repeat( '1', 64 );
		$this->assertQuery(
			"CREATE TABLE _tmp_bit_defaults (
				no_width BIT DEFAULT 1,
				true_literal BIT(1) DEFAULT TRUE,
				bit_literal BIT(8) DEFAULT b'11111111',
				leading_zeros BIT(8) DEFAULT b'0000000011111111',
				hex_number BIT(8) DEFAULT 0x00FF,
				integer_number BIT(8) DEFAULT 255,
				bits_64 BIT(64) DEFAULT b'$bits_64',
				expression BIT(8) DEFAULT (b'111111111')
			)"
		);
		$this->assertQuery( "ALTER TABLE _tmp_bit_defaults ALTER COLUMN no_width SET DEFAULT b'01'" );
		$this->assertQuery( "ALTER TABLE _tmp_bit_defaults ALTER COLUMN true_literal SET DEFAULT (b'1')" );

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_bit_defaults' );
		$create_table = $this->last_result[0]->{'Create Table'};
		$this->assertStringContainsString( "`no_width` bit(1) DEFAULT b'1',", $create_table );
		$this->assertStringContainsString( "`true_literal` bit(1) DEFAULT b'1',", $create_table );
		$this->assertStringContainsString( "`bit_literal` bit(8) DEFAULT b'11111111',", $create_table );
		$this->assertStringContainsString( "`leading_zeros` bit(8) DEFAULT b'11111111',", $create_table );
		$this->assertStringContainsString( "`hex_number` bit(8) DEFAULT b'11111111',", $create_table );
		$this->assertStringContainsString( "`integer_number` bit(8) DEFAULT b'11111111',", $create_table );
		$this->assertStringContainsString( "`bits_64` bit(64) DEFAULT b'$bits_64',", $create_table );

		// Like in MySQL, an expression default is not checked.
		$this->assertStringContainsString( "`expression` bit(8) DEFAULT (b'111111111')", $create_table );
	}

	public function testRejectsStoredBitDefaultValueOfMoreThan64Bits(): void {
		// Only a driver version without the width check could store such a default.
		$this->assertQuery( 'CREATE TABLE _tmp_bit_defaults (id INT, b BIT(64))' );
		$this->sqlite->exec(
			sprintf(
				"UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = 'b''1%s''' WHERE table_name = '_tmp_bit_defaults' AND column_name = 'b'",
				str_repeat( '0', 64 )
			)
		);

		$exception = null;
		try {
			$this->query( 'ALTER TABLE _tmp_bit_defaults ADD COLUMN c INT' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( array( '42000', 1067, "Invalid default value for 'b'" ), $exception->errorInfo );

		// The table is not changed.
		$this->assertQuery( 'SHOW COLUMNS FROM _tmp_bit_defaults' );
		$this->assertSame( array( 'id', 'b' ), array_column( $this->last_result, 'Field' ) );
	}

	/**
	 * @dataProvider invalidBitWidthQueries
	 */
	public function testRejectsInvalidBitWidths( string $query, string $message, string $sqlstate, int $code ): void {
		$this->assertQuery( 'CREATE TABLE _tmp_invalid_bit_width (id INT, b BIT(8))' );

		$exception = null;
		try {
			$this->query( $query );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertStringEndsWith( ": $code $message", $exception->getMessage() );
		$this->assertSame( $sqlstate, $exception->getCode() );
		$this->assertSame( array( $sqlstate, $code, $message ), $exception->errorInfo );

		// The table is not changed.
		$this->assertQuery( 'SHOW CREATE TABLE _tmp_invalid_bit_width' );
		$this->assertStringContainsString( '`b` bit(8) DEFAULT NULL', $this->last_result[0]->{'Create Table'} );
	}

	public static function invalidBitWidthQueries(): array {
		$too_wide     = array( "Display width out of range for column 'b' (max = 64)", '42000', 1439 );
		$invalid_size = array( "Invalid size for column 'b'.", 'HY000', 3013 );

		return array(
			'CREATE 65 bits'            => array_merge( array( 'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(65))' ), $too_wide ),
			'CREATE leading zero'       => array_merge( array( 'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(065))' ), $too_wide ),
			'CREATE 65 bits, default'   => array_merge( array( 'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(65) DEFAULT -1)' ), $too_wide ),
			'ADD 65 bits'               => array(
				'ALTER TABLE _tmp_invalid_bit_width ADD COLUMN c BIT(65)',
				"Display width out of range for column 'c' (max = 64)",
				'42000',
				1439,
			),
			'MODIFY 65 bits'            => array_merge( array( 'ALTER TABLE _tmp_invalid_bit_width MODIFY COLUMN b BIT(65)' ), $too_wide ),
			'CHANGE 65 bits'            => array_merge( array( 'ALTER TABLE _tmp_invalid_bit_width CHANGE COLUMN b b BIT(65)' ), $too_wide ),
			'CREATE 4294967295 bits'    => array_merge( array( 'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(4294967295))' ), $too_wide ),
			'CREATE more than 32 bits'  => array(
				'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(4294967296))',
				"Display width out of range for column 'b' (max = 4294967295)",
				'42000',
				1439,
			),
			'CREATE more than 64 bits'  => array(
				'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(99999999999999999999))',
				"Display width out of range for column 'b' (max = 4294967295)",
				'42000',
				1439,
			),
			'CREATE zero bits'          => array_merge( array( 'CREATE TABLE _tmp_created_invalid_bit_width (b BIT(0))' ), $invalid_size ),
			'CREATE zero bits, default' => array_merge( array( "CREATE TABLE _tmp_created_invalid_bit_width (b BIT(0) DEFAULT b'1')" ), $invalid_size ),
			'MODIFY zero bits'          => array_merge( array( 'ALTER TABLE _tmp_invalid_bit_width MODIFY COLUMN b BIT(0)' ), $invalid_size ),
		);
	}

	public function testBitWidthIgnoresLengthsInColumnExpressions(): void {
		$this->assertQuery( "CREATE TABLE _tmp_bit_widths (b BIT CHECK (CAST(b AS CHAR(100)) <> ''))" );

		$this->assertQuery(
			"SELECT COLUMN_TYPE, NUMERIC_PRECISION FROM information_schema.columns WHERE table_name = '_tmp_bit_widths'"
		);
		$this->assertEquals(
			array(
				(object) array(
					'COLUMN_TYPE'       => 'bit(1)',
					'NUMERIC_PRECISION' => '1',
				),
			),
			$this->last_result
		);
	}

	public function testUpdateWithBitColumnDefaultValue(): void {
		$this->assertQuery(
			"CREATE TABLE _tmp_bit_defaults (
				id INT,
				maintenance BIT(4) DEFAULT b'0101'
			)"
		);

		$this->assertQuery( 'INSERT INTO _tmp_bit_defaults (id, maintenance) VALUES (1, 0)' );
		$this->assertQuery( 'UPDATE _tmp_bit_defaults SET maintenance = DEFAULT' );
		$this->assertQuery( 'SELECT maintenance FROM _tmp_bit_defaults' );
		$results = $this->last_result;
		$this->assertEquals( array( (object) array( 'maintenance' => '5' ) ), $results );
	}

	/**
	 * @dataProvider sqlModesForBitValues
	 */
	public function testSaveBinaryStringsToBitColumns( string $sql_mode ): void {
		$this->assertQuery( "SET sql_mode = '$sql_mode'" );
		$this->assertQuery( 'CREATE TABLE t (id INT, b BIT(16))' );
		$this->assertQuery(
			"INSERT INTO t (id, b) VALUES
				(1, b'101'),
				(2, 0x0102),
				(3, _binary '\x01'),
				(4, _binary '\\0'),
				(5, x''),
				(6, 7),
				(7, NULL)"
		);
		$this->assertQuery( "UPDATE t SET b = b'11' WHERE id = 6" );
		$this->assertQuery( 'INSERT INTO t (id, b) SELECT 8, 0x00ff00 FROM t WHERE id = 1' );

		$result = $this->assertQuery( 'SELECT id, b + 0 AS b FROM t ORDER BY id' );
		$this->assertSame(
			array( '5', '258', '1', '0', '0', '3', null, '65280' ),
			array_column( $result, 'b' )
		);
	}

	public static function sqlModesForBitValues(): array {
		return array(
			'non-strict mode' => array( 'NO_AUTO_VALUE_ON_ZERO' ),
			'strict mode'     => array( 'STRICT_TRANS_TABLES' ),
		);
	}

	public function testSaveMysqldumpRowWithBitColumns(): void {
		// A row of the Ninja Forms "nf3_forms" table, as mysqldump writes it.
		$this->assertQuery( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		$this->assertQuery(
			'CREATE TABLE `wp_nf3_forms` (
				`id` int NOT NULL AUTO_INCREMENT,
				`title` longtext,
				`key` longtext,
				`created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				`updated_at` datetime DEFAULT NULL,
				`views` int DEFAULT NULL,
				`subs` int DEFAULT NULL,
				`form_title` longtext,
				`default_label_pos` varchar(15),
				`show_title` bit(1),
				`clear_complete` bit(1),
				`hide_complete` bit(1),
				`logged_in` bit(1),
				`seq_num` int,
				PRIMARY KEY (`id`)
			)'
		);
		$this->assertQuery(
			"INSERT INTO `wp_nf3_forms` VALUES (1,'Contact Me','','2016-08-24 16:39:20',NULL,NULL,NULL,'Contact Me','above',_binary '\x01',_binary '\x01',_binary '\x01',_binary '\\0',6)"
		);

		$result = $this->assertQuery( 'SELECT show_title + 0 AS show_title, logged_in + 0 AS logged_in FROM `wp_nf3_forms`' );
		$this->assertEquals(
			array(
				(object) array(
					'show_title' => '1',
					'logged_in'  => '0',
				),
			),
			$result
		);
	}

	public function testRejectBinaryStringsOfMoreThan64BitsInBitColumns(): void {
		$this->assertQuery( 'CREATE TABLE t (b BIT(64))' );

		// Leading zero bytes of a binary string are ignored.
		$this->assertQuery( "INSERT INTO t VALUES (_binary '\\0\x7f\xff\xff\xff\xff\xff\xff\xff')" );
		$this->assertSame( '9223372036854775807', $this->assertQuery( 'SELECT b + 0 AS b FROM t' )[0]->b );

		$this->assertQueryError(
			"INSERT INTO t VALUES (_binary '\x01\xff\xff\xff\xff\xff\xff\xff\xff')",
			'Data too long for a BIT column.'
		);
	}

	public function testRejectBitValuesThatUseThe64thBit(): void {
		$this->assertQuery( 'CREATE TABLE t (b BIT(64))' );
		$this->assertQuery( 'INSERT INTO t VALUES (0x7FFFFFFFFFFFFFFF)' );
		$this->assertSame( '9223372036854775807', $this->assertQuery( 'SELECT b + 0 AS b FROM t' )[0]->b );

		foreach ( array( '0x8000000000000000', '0x8000000000000001', '0xFFFFFFFFFFFFFFFF' ) as $value ) {
			$this->assertQueryError(
				"INSERT INTO t VALUES ($value)",
				'BIT values that use the 64th bit are not supported.'
			);
		}
	}

	public function testEvaluateBitValuesForEachUpdatedRow(): void {
		$calls    = 0;
		$callback = static function () use ( &$calls ) {
			return ++$calls;
		};
		if ( $this->sqlite instanceof Pdo\Sqlite ) {
			$this->sqlite->createFunction( 'bit_test_counter', $callback, 0 );
		} else {
			$this->sqlite->sqliteCreateFunction( 'bit_test_counter', $callback, 0 );
		}

		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, b BIT(8))' );
		$this->assertQuery( 'INSERT INTO t VALUES (1, 0), (2, 0), (3, 0)' );

		$this->assertQuery( 'UPDATE t SET b = bit_test_counter()' );
		$this->assertSame( 3, $calls );
		$result = $this->assertQuery( 'SELECT b + 0 AS b FROM t ORDER BY id' );
		$this->assertSame( array( '1', '2', '3' ), array_column( $result, 'b' ) );

		$calls = 0;
		$this->assertQuery( 'INSERT INTO t VALUES (1, 0), (2, 0), (3, 0) ON DUPLICATE KEY UPDATE b = bit_test_counter()' );
		$this->assertSame( 3, $calls );
		$result = $this->assertQuery( 'SELECT b + 0 AS b FROM t ORDER BY id' );
		$this->assertSame( array( '1', '2', '3' ), array_column( $result, 'b' ) );
	}

	public function testSelectIndexHintForce() {
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$result = $this->assertQuery(
			'SELECT 1 as output FROM _options FORCE INDEX (PRIMARY, post_parent) WHERE 1=1'
		);
		$this->assertEquals( 1, $result[0]->output );
	}

	public function testSelectIndexHintUseGroup() {
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$result = $this->assertQuery(
			'SELECT 1 as output FROM _options USE KEY FOR GROUP BY (PRIMARY, post_parent) WHERE 1=1'
		);
		$this->assertEquals( 1, $result[0]->output );
	}

	public function testDateAddFunction() {
		// second
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 SECOND) as output'
		);
		$this->assertEquals( '2008-01-02 13:29:18', $result[0]->output );

		// minute
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 MINUTE) as output'
		);
		$this->assertEquals( '2008-01-02 13:30:17', $result[0]->output );

		// hour
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 HOUR) as output'
		);
		$this->assertEquals( '2008-01-02 14:29:17', $result[0]->output );

		// day
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 DAY) as output'
		);
		$this->assertEquals( '2008-01-03 13:29:17', $result[0]->output );

		// week
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 WEEK) as output'
		);
		$this->assertEquals( '2008-01-09 13:29:17', $result[0]->output );

		// month
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 MONTH) as output'
		);
		$this->assertEquals( '2008-02-02 13:29:17', $result[0]->output );

		// year
		$result = $this->assertQuery(
			'SELECT DATE_ADD("2008-01-02 13:29:17", INTERVAL 1 YEAR) as output'
		);
		$this->assertEquals( '2009-01-02 13:29:17', $result[0]->output );
	}

	public function testDateSubFunction() {
		// second
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 SECOND) as output'
		);
		$this->assertEquals( '2008-01-02 13:29:16', $result[0]->output );

		// minute
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 MINUTE) as output'
		);
		$this->assertEquals( '2008-01-02 13:28:17', $result[0]->output );

		// hour
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 HOUR) as output'
		);
		$this->assertEquals( '2008-01-02 12:29:17', $result[0]->output );

		// day
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 DAY) as output'
		);
		$this->assertEquals( '2008-01-01 13:29:17', $result[0]->output );

		// week
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 WEEK) as output'
		);
		$this->assertEquals( '2007-12-26 13:29:17', $result[0]->output );

		// month
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 MONTH) as output'
		);
		$this->assertEquals( '2007-12-02 13:29:17', $result[0]->output );

		// year
		$result = $this->assertQuery(
			'SELECT DATE_SUB("2008-01-02 13:29:17", INTERVAL 1 YEAR) as output'
		);
		$this->assertEquals( '2007-01-02 13:29:17', $result[0]->output );
	}

	public function testDateAddFunctionWithNegativeAndComputedIntervals() {
		// Expected values were taken from MySQL 8.4.
		$result = $this->assertQuery(
			"SELECT DATE_ADD('2024-01-01 10:00:00', INTERVAL -5 HOUR) as output"
		);
		$this->assertEquals( '2024-01-01 05:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT DATE_SUB('2024-01-01 10:00:00', INTERVAL -5 HOUR) as output"
		);
		$this->assertEquals( '2024-01-01 15:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT DATE_SUB('2024-01-01 10:00:00', INTERVAL 2 * 3 HOUR) as output"
		);
		$this->assertEquals( '2024-01-01 04:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT DATE_ADD('2024-01-01 10:00:00', INTERVAL 1 week) as output"
		);
		$this->assertEquals( '2024-01-08 10:00:00', $result[0]->output );
	}

	public function testIntervalArithmetic() {
		// Expected values were taken from MySQL 8.4.
		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' - INTERVAL 5 HOUR as output"
		);
		$this->assertEquals( '2024-01-01 05:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 5 HOUR as output"
		);
		$this->assertEquals( '2024-01-01 15:00:00', $result[0]->output );

		// Intervals chain from left to right.
		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 5 HOUR + INTERVAL 1 DAY as output"
		);
		$this->assertEquals( '2024-01-02 15:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 DAY - INTERVAL 5 HOUR as output"
		);
		$this->assertEquals( '2024-01-02 05:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 WEEK as output"
		);
		$this->assertEquals( '2024-01-08 10:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 hour as output"
		);
		$this->assertEquals( '2024-01-01 11:00:00', $result[0]->output );

		// The value is an expression, and may be negative or a string.
		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' - INTERVAL 2 * 3 HOUR as output"
		);
		$this->assertEquals( '2024-01-01 04:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL -5 HOUR as output"
		);
		$this->assertEquals( '2024-01-01 05:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL '5' HOUR as output"
		);
		$this->assertEquals( '2024-01-01 15:00:00', $result[0]->output );

		// NULL on either side yields NULL.
		$result = $this->assertQuery( 'SELECT NULL + INTERVAL 1 DAY as output' );
		$this->assertNull( $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL NULL DAY as output"
		);
		$this->assertNull( $result[0]->output );

		// The case from the original report.
		$result = $this->assertQuery(
			"SELECT DATE('2024-01-01 10:00:00' - INTERVAL 5 HOUR) as output"
		);
		$this->assertEquals( '2024-01-01', $result[0]->output );
	}

	public function testIntervalArithmeticOnColumns() {
		$this->assertQuery( 'CREATE TABLE _events (id INT, occurred_at DATETIME)' );
		$this->assertQuery(
			"INSERT INTO _events VALUES (1, '2024-01-01 10:00:00'), (2, '2024-01-03 10:00:00'), (3, NULL)"
		);

		// Expected values were taken from MySQL 8.4.
		$result = $this->assertQuery(
			'SELECT id, occurred_at - INTERVAL 1 DAY as output FROM _events ORDER BY id'
		);
		$this->assertEquals( '2023-12-31 10:00:00', $result[0]->output );
		$this->assertEquals( '2024-01-02 10:00:00', $result[1]->output );
		$this->assertNull( $result[2]->output );

		$result = $this->assertQuery(
			"SELECT id FROM _events WHERE occurred_at > '2024-01-02 00:00:00' - INTERVAL 1 DAY ORDER BY id"
		);
		$this->assertEquals( array( 1, 2 ), array_map( 'intval', array_column( $result, 'id' ) ) );

		// Conditions after the interval are not part of it.
		$this->assertQuery(
			"DELETE FROM _events WHERE occurred_at < '2024-01-03 00:00:00' - INTERVAL 1 DAY AND id = 99"
		);
		$result = $this->assertQuery( 'SELECT COUNT(*) as count FROM _events' );
		$this->assertEquals( 3, $result[0]->count );
	}

	public function testIntervalArithmeticOnDates() {
		// Expected values were taken from MySQL 8.4.
		// Adding only date units to a date returns a date.
		$result = $this->assertQuery( "SELECT '2024-01-01' + INTERVAL 1 DAY as output" );
		$this->assertEquals( '2024-01-02', $result[0]->output );

		$result = $this->assertQuery( "SELECT '2024-01-01' + INTERVAL 1 DAY + INTERVAL 1 MONTH as output" );
		$this->assertEquals( '2024-02-02', $result[0]->output );

		$result = $this->assertQuery( "SELECT '2024-01-01' - INTERVAL 1 YEAR as output" );
		$this->assertEquals( '2023-01-01', $result[0]->output );

		$result = $this->assertQuery( "SELECT DATE_ADD('2024-01-01', INTERVAL 1 WEEK) as output" );
		$this->assertEquals( '2024-01-08', $result[0]->output );

		$result = $this->assertQuery( "SELECT DATE_SUB('2024-01-01', INTERVAL 1 QUARTER) as output" );
		$this->assertEquals( '2023-10-01', $result[0]->output );

		// Time units and datetime inputs return a datetime.
		$result = $this->assertQuery( "SELECT '2024-01-01' + INTERVAL 30 SECOND as output" );
		$this->assertEquals( '2024-01-01 00:00:30', $result[0]->output );

		$result = $this->assertQuery( "SELECT '2024-01-01' + INTERVAL 1 DAY - INTERVAL 1 HOUR as output" );
		$this->assertEquals( '2024-01-01 23:00:00', $result[0]->output );

		$result = $this->assertQuery( "SELECT '2024-01-01 00:00:00' + INTERVAL 1 DAY as output" );
		$this->assertEquals( '2024-01-02 00:00:00', $result[0]->output );

		$this->assertQuery( 'CREATE TABLE _events (id INT, d DATE, dt DATETIME)' );
		$this->assertQuery(
			"INSERT INTO _events VALUES (1, '2024-01-01', '2024-01-01 00:00:00'), (2, '2024-01-02', '2024-01-02 00:00:00'), (3, '2024-01-03', '2024-01-03 00:00:00')"
		);

		$result = $this->assertQuery(
			'SELECT d + INTERVAL 1 DAY as date_output, dt + INTERVAL 1 DAY as datetime_output, d + INTERVAL 1 HOUR as hour_output FROM _events WHERE id = 1'
		);
		$this->assertEquals( '2024-01-02', $result[0]->date_output );
		$this->assertEquals( '2024-01-02 00:00:00', $result[0]->datetime_output );
		$this->assertEquals( '2024-01-01 01:00:00', $result[0]->hour_output );

		// Comparisons with dates match the same rows as in MySQL.
		$result = $this->assertQuery( "SELECT id FROM _events WHERE d = '2024-01-03' - INTERVAL 1 DAY" );
		$this->assertEquals( array( 2 ), array_map( 'intval', array_column( $result, 'id' ) ) );

		$result = $this->assertQuery( "SELECT COUNT(*) as count FROM _events WHERE DATE_ADD(d, INTERVAL 7 DAY) = '2024-01-08'" );
		$this->assertEquals( 1, $result[0]->count );

		$this->assertQuery( "DELETE FROM _events WHERE d < '2024-01-03' - INTERVAL 1 DAY" );
		$result = $this->assertQuery( 'SELECT id FROM _events ORDER BY id' );
		$this->assertEquals( array( 2, 3 ), array_map( 'intval', array_column( $result, 'id' ) ) );
	}

	public function testIntervalArithmeticPrefixForm() {
		// TODO: With LALR(1), assert MySQL results instead of expecting errors.
		// Keep the DELETE regression check to verify that unrelated rows survive.
		$this->assertQuery( 'CREATE TABLE _events (id INT, occurred_at DATETIME)' );
		$this->assertQuery(
			"INSERT INTO _events VALUES (1, '2024-01-01 10:00:00'), (2, '2024-01-03 10:00:00')"
		);

		$error = 'MySQL query not supported. Cause: INTERVAL n unit followed by "+"; use "(expr + INTERVAL n unit)" instead';
		$this->assertQueryError( "SELECT INTERVAL 5 HOUR + '2024-01-01 10:00:00'", $error );
		$this->assertQueryError(
			"DELETE FROM _events WHERE INTERVAL 30 DAY + occurred_at < '2025-01-01' AND id = 99",
			$error
		);

		// The parser treats a suffix interval followed by "+" as a prefix interval.
		$this->assertQueryError( "SELECT '2024-01-01 10:00:00' + INTERVAL 1 DAY + 0", $error );
		$this->assertQueryError( "SELECT '2024-01-01 10:00:00' - INTERVAL 1 DAY + 0", $error );

		$result = $this->assertQuery( 'SELECT COUNT(*) as count FROM _events' );
		$this->assertEquals( 2, $result[0]->count );
	}

	public function testIntervalArithmeticOnPartialOperand() {
		// TODO: With LALR(1), replace these rejection tests with MySQL result checks.
		// The parser applies the interval to the date alone.
		// MySQL applies it to the sum, so reject the unparenthesized expression.
		$this->assertQueryError(
			"SELECT 1 + '2024-01-01' + INTERVAL 1 DAY",
			'MySQL query not supported. Cause: INTERVAL after the "+" operator; add parentheses to make the grouping explicit'
		);

		$this->assertQueryError(
			"SELECT 2 * '2024-01-01' - INTERVAL 1 DAY",
			'MySQL query not supported. Cause: INTERVAL after the "*" operator; add parentheses to make the grouping explicit'
		);

		// MySQL groups "|" like the parser, but it is rejected for simplicity.
		$this->assertQueryError(
			"SELECT 0 | '2024-01-01' + INTERVAL 1 DAY",
			'MySQL query not supported. Cause: INTERVAL after the "|" operator; add parentheses to make the grouping explicit'
		);
	}

	public function testIntervalArithmeticUnits() {
		$this->assertQuery( 'CREATE TABLE _events (id INT, occurred_at DATETIME)' );
		$this->assertQuery(
			"INSERT INTO _events VALUES (1, '2024-01-01 10:00:00'), (2, '2024-01-03 10:00:00'), (3, NULL)"
		);

		// Expected values were taken from MySQL 8.4.
		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 QUARTER as output"
		);
		$this->assertEquals( '2024-04-01 10:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 2 * 2 QUARTER as output"
		);
		$this->assertEquals( '2025-01-01 10:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT DATE_SUB('2024-01-01 10:00:00', INTERVAL -2 QUARTER) as output"
		);
		$this->assertEquals( '2024-07-01 10:00:00', $result[0]->output );

		// The SQL_TSI_* units are synonyms for the plain units.
		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 SQL_TSI_HOUR as output"
		);
		$this->assertEquals( '2024-01-01 11:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT '2024-01-01 10:00:00' - INTERVAL 1 SQL_TSI_QUARTER as output"
		);
		$this->assertEquals( '2023-10-01 10:00:00', $result[0]->output );

		$result = $this->assertQuery(
			"SELECT DATE_ADD('2024-01-01 10:00:00', INTERVAL 2 SQL_TSI_WEEK) as output"
		);
		$this->assertEquals( '2024-01-15 10:00:00', $result[0]->output );

		$this->assertQuery( 'UPDATE _events SET occurred_at = occurred_at + INTERVAL 1 QUARTER' );
		$result = $this->assertQuery( 'SELECT occurred_at FROM _events ORDER BY id' );
		$this->assertEquals( '2024-04-01 10:00:00', $result[0]->occurred_at );
		$this->assertEquals( '2024-04-03 10:00:00', $result[1]->occurred_at );
		$this->assertNull( $result[2]->occurred_at );
	}

	public function testIntervalArithmeticWithUnsupportedUnits() {
		// SQLite DATETIME() drops fractional seconds.
		$this->assertQueryError(
			"SELECT '2024-01-01 10:00:00' + INTERVAL 1 MICROSECOND",
			'MySQL query not supported. Cause: INTERVAL unit: MICROSECOND'
		);

		$this->assertQueryError(
			"SELECT DATE_ADD('2024-01-01 10:00:00', INTERVAL '1:30' HOUR_MINUTE)",
			'MySQL query not supported. Cause: INTERVAL unit: HOUR_MINUTE'
		);
	}

	public function testLeftFunction1Char() {
		$result = $this->assertQuery(
			'SELECT LEFT("abc", 1) as output'
		);
		$this->assertEquals( 'a', $result[0]->output );
	}

	public function testLeftFunction5Chars() {
		$result = $this->assertQuery(
			'SELECT LEFT("Lorem ipsum", 5) as output'
		);
		$this->assertEquals( 'Lorem', $result[0]->output );
	}

	public function testLeftFunctionNullString() {
		$result = $this->assertQuery(
			'SELECT LEFT(NULL, 5) as output'
		);
		$this->assertEquals( null, $result[0]->output );
	}

	public function testLeftFunctionNullLength() {
		$result = $this->assertQuery(
			'SELECT LEFT("Test", NULL) as output'
		);
		$this->assertEquals( null, $result[0]->output );
	}

	public function testInsertSelectFromDual() {
		$result = $this->assertQuery(
			'INSERT INTO _options (option_name, option_value) SELECT "A", "b" FROM DUAL WHERE ( SELECT NULL FROM DUAL ) IS NULL'
		);
		$this->assertEquals( 1, $result );
	}

	public function testCreateTemporaryTable() {
		$this->assertQuery(
			"CREATE TEMPORARY TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);
		$this->assertQuery(
			'DROP TEMPORARY TABLE _tmp_table;'
		);
	}

	public function testShowTablesLike() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);
		$this->assertQuery(
			"CREATE TABLE _tmp_table_2 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"SHOW TABLES LIKE '_tmp_table';"
		);
		$this->assertEquals(
			array(
				(object) array(
					'Tables_in_wp' => '_tmp_table',
				),
			),
			$this->last_result
		);

		$this->assertQuery(
			"SHOW FULL TABLES LIKE '_tmp_table';"
		);
		$this->assertEquals(
			array(
				(object) array(
					'Tables_in_wp' => '_tmp_table',
					'Table_type'   => 'BASE TABLE',
				),
			),
			$this->last_result
		);
	}

	public function testShowTablesWithQuotedDatabaseIdentifier(): void {
		$pdo_class    = PHP_VERSION_ID >= 80400 ? Pdo\Sqlite::class : PDO::class;
		$this->sqlite = new $pdo_class( 'sqlite::memory:' );
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=db`name',
			null,
			null,
			array( 'sqlite_pdo' => $this->sqlite )
		);
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );

		$this->assertQuery( 'CREATE TABLE `table name` (id INT)' );

		$result = $this->assertQuery( 'SHOW TABLES' );
		$this->assertSame( 'Tables_in_db`name', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertEquals(
			array(
				(object) array(
					'Tables_in_db`name' => 'table name',
				),
			),
			$result
		);

		$result = $this->assertQuery( 'SHOW FULL TABLES FROM `db``name`' );
		$this->assertSame( 'Tables_in_db`name', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Table_type', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertEquals(
			array(
				(object) array(
					'Tables_in_db`name' => 'table name',
					'Table_type'        => 'BASE TABLE',
				),
			),
			$result
		);
	}

	public function testShowTableStatusFrom() {
		// Created in setUp() function
		$this->assertQuery( 'DROP TABLE _options' );
		$this->assertQuery( 'DROP TABLE _dates' );

		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			'SHOW TABLE STATUS FROM wp;'
		);

		$this->assertCount(
			1,
			$this->last_result
		);
	}

	public function testShowTableStatusIn() {
		// Created in setUp() function
		$this->assertQuery( 'DROP TABLE _options' );
		$this->assertQuery( 'DROP TABLE _dates' );

		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			'SHOW TABLE STATUS IN wp;'
		);

		$this->assertCount(
			1,
			$this->last_result
		);
	}

	public function testShowTableStatusInTwoTables() {
		// Created in setUp() function
		$this->assertQuery( 'DROP TABLE _options' );
		$this->assertQuery( 'DROP TABLE _dates' );

		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"CREATE TABLE _tmp_table2 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);
		$this->assertQuery(
			'SHOW TABLE STATUS IN wp;'
		);

		$this->assertCount(
			2,
			$this->last_result
		);
	}

	public function testShowTableStatusLike() {
		// Created in setUp() function
		$this->assertQuery( 'DROP TABLE _options' );
		$this->assertQuery( 'DROP TABLE _dates' );

		$this->assertQuery(
			"CREATE TABLE _tmp_table1 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"CREATE TABLE _tmp_table2 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"CREATE TABLE _another_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"SHOW TABLE STATUS LIKE '_tmp_table%';"
		);
		$this->assertCount(
			2,
			$this->last_result
		);
		$this->assertEquals(
			'_tmp_table1',
			$this->last_result[0]->Name
		);
	}

	public function testShowTableStatusWhere() {
		// Created in setUp() function
		$this->assertQuery( 'DROP TABLE _options' );
		$this->assertQuery( 'DROP TABLE _dates' );

		$this->assertQuery(
			"CREATE TABLE _tmp_table1 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"CREATE TABLE _tmp_table2 (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);

		$this->assertQuery(
			"SHOW TABLE STATUS WHERE SUBSTR(Name, 11, 1) = '1'"
		);
		$this->assertCount(
			1,
			$this->last_result
		);
		$this->assertEquals(
			'_tmp_table1',
			$this->last_result[0]->Name
		);
	}

	public function testCreateTable() {
		$result = $this->assertQuery(
			"CREATE TABLE wptests_users (
				ID bigint(20) unsigned NOT NULL auto_increment,
				user_login varchar(60) NOT NULL default '',
				user_pass varchar(255) NOT NULL default '',
				user_nicename varchar(50) NOT NULL default '',
				user_email varchar(100) NOT NULL default '',
				user_url varchar(100) NOT NULL default '',
				user_registered datetime NOT NULL default '0000-00-00 00:00:00',
				user_activation_key varchar(255) NOT NULL default '',
				user_status int(11) NOT NULL default '0',
				display_name varchar(250) NOT NULL default '',
				PRIMARY KEY  (ID),
				KEY user_login_key (user_login),
				KEY user_nicename (user_nicename),
				KEY user_email (user_email)
			) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
		);
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE wptests_users;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'ID',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => null,
					'Extra'   => 'auto_increment',
				),
				(object) array(
					'Field'   => 'user_login',
					'Type'    => 'varchar(60)',
					'Null'    => 'NO',
					'Key'     => 'MUL',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_pass',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_nicename',
					'Type'    => 'varchar(50)',
					'Null'    => 'NO',
					'Key'     => 'MUL',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_email',
					'Type'    => 'varchar(100)',
					'Null'    => 'NO',
					'Key'     => 'MUL',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_url',
					'Type'    => 'varchar(100)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_registered',
					'Type'    => 'datetime',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '0000-00-00 00:00:00',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_activation_key',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'user_status',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'display_name',
					'Type'    => 'varchar(250)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testCreateTableWithTrailingComma() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_users (
				ID bigint(20) unsigned NOT NULL auto_increment,
				PRIMARY KEY  (ID)
			) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
		);
		$this->assertSame( 0, $result );
	}

	public function testCreateTableSpatialIndex() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_users (
				ID bigint(20) unsigned NOT NULL auto_increment,
				UNIQUE KEY (ID)
			)'
		);
		$this->assertSame( 0, $result );
	}

	public function testCreateTableWithMultiValueColumnTypeModifiers() {
		$result = $this->assertQuery(
			"CREATE TABLE wptests_users (
				ID bigint(20) unsigned NOT NULL auto_increment,
				decimal_column DECIMAL(10,2) NOT NULL DEFAULT 0,
				float_column FLOAT(10,2) NOT NULL DEFAULT 0,
				enum_column ENUM('a', 'b', 'c') NOT NULL DEFAULT 'a',
				PRIMARY KEY  (ID)
			)"
		);
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE wptests_users;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'ID',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => null,
					'Extra'   => 'auto_increment',
				),
				(object) array(
					'Field'   => 'decimal_column',
					'Type'    => 'decimal(10,2)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 0,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'float_column',
					'Type'    => 'float(10,2)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 0,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'enum_column',
					'Type'    => "enum('a','b','c')",
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'a',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testAlterTableAddAndDropColumn() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL default ''
			);"
		);
		$this->assertSame( 0, $result );

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table ADD COLUMN `column` int;' );
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'column',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table ADD `column2` int;' );
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'column',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'column2',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table DROP COLUMN `column`;' );
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'column2',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table DROP `column2`;' );
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testAlterTableAddNotNullVarcharColumn() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL default ''
			);"
		);

		$result = $this->assertQuery( "ALTER TABLE _tmp_table ADD COLUMN `column` VARCHAR(20) NOT NULL DEFAULT 'foo';" );
		$this->assertSame( 0, $result );

		$this->assertQuery( 'DESCRIBE _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'column',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'foo',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testAlterTableAddColumnList(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		// ADD (...) syntax.
		$this->assertQuery( "ALTER TABLE t ADD (a INT, b VARCHAR(10) NOT NULL DEFAULT 'x')" );

		// ADD COLUMN (...) syntax.
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN (c INT)' );

		$this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'a',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'b',
					'Type'    => 'varchar(10)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'x',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'c',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$this->last_result
		);

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  `a` int DEFAULT NULL,',
					"  `b` varchar(10) NOT NULL DEFAULT 'x',",
					'  `c` int DEFAULT NULL',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);

		$this->assertQuery( 'INSERT INTO t (id, a, c) VALUES (1, 2, 3)' );
		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'id' => '1',
					'a'  => '2',
					'b'  => 'x',
					'c'  => '3',
				),
			),
			$this->last_result
		);
	}

	public function testAlterTableAddColumnListWithConstraints(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		$this->assertQuery(
			'ALTER TABLE t ADD (
				a INT AUTO_INCREMENT PRIMARY KEY,
				b INT UNIQUE,
				INDEX idx_c (c),
				c INT,
				CONSTRAINT chk_c CHECK (c > 0)
			)'
		);

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  `a` int NOT NULL AUTO_INCREMENT,',
					'  `b` int DEFAULT NULL,',
					'  `c` int DEFAULT NULL,',
					'  PRIMARY KEY (`a`),',
					'  UNIQUE KEY `b` (`b`),',
					'  KEY `idx_c` (`c`),',
					'  CONSTRAINT `chk_c` CHECK (c > 0)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);

		// Insert valid data.
		$this->assertQuery( 'INSERT INTO t (c) VALUES (1)' );
		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'id' => null,
					'a'  => '1',
					'b'  => null,
					'c'  => '1',
				),
			),
			$this->last_result
		);

		// Insert invalid data.
		$this->assertQueryError(
			'INSERT INTO t (c) VALUES (0)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: chk_c'
		);
	}

	public function testAlterTableAddIndexList(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT, b INT)' );
		$this->assertQuery( 'ALTER TABLE t ADD (INDEX idx_a (a), UNIQUE KEY uk_b (b))' );

		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `a` int DEFAULT NULL,',
					'  `b` int DEFAULT NULL,',
					'  UNIQUE KEY `uk_b` (`b`),',
					'  KEY `idx_a` (`a`)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);
	}

	public function testAlterTableAddColumnListErrors(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		$this->assertQueryError(
			'ALTER TABLE t ADD (a INT, id INT)',
			"SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'id'"
		);
		$this->assertQueryError(
			'ALTER TABLE t ADD (a INT, a INT)',
			"SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'a'"
		);
		$this->assertQueryError(
			'ALTER TABLE t ADD (a INT, INDEX (b))',
			"SQLSTATE[42000]: Syntax error or access violation: 1072 Key column 'b' doesn't exist in table"
		);

		// The table is unchanged.
		$this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$this->last_result
		);
	}

	public function testColumnWithOnUpdate() {
		// CREATE TABLE with ON UPDATE
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id int(11) NOT NULL,
				created_at timestamp NULL ON UPDATE CURRENT_TIMESTAMP
			);'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => 'on update CURRENT_TIMESTAMP',
				),
			),
			$results
		);

		// ADD COLUMN with ON UPDATE
		$this->assertQuery(
			'ALTER TABLE _tmp_table ADD COLUMN updated_at timestamp NULL ON UPDATE CURRENT_TIMESTAMP'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => 'on update CURRENT_TIMESTAMP',
				),
				(object) array(
					'Field'   => 'updated_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => 'on update CURRENT_TIMESTAMP',
				),
			),
			$results
		);

		// ON UPDATE is emulated in UPDATE statements, without triggers
		$results = $this->assertQuery( "SELECT * FROM sqlite_master WHERE type = 'trigger'" );
		$this->assertEquals( array(), $results );

		// on INSERT, no timestamps are expected
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 1' );
		$this->assertNull( $result[0]->created_at );
		$this->assertNull( $result[0]->updated_at );

		// on UPDATE, we expect timestamps in form YYYY-MM-DD HH:MM:SS
		$this->assertQuery( 'UPDATE _tmp_table SET id = 2 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 2' );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->created_at );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->updated_at );

		// drop ON UPDATE
		$this->assertQuery(
			'ALTER TABLE _tmp_table
			CHANGE created_at created_at timestamp NULL,
			CHANGE COLUMN updated_at updated_at timestamp NULL'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'updated_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		// now, no timestamps are expected
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (10)' );
		$this->assertQuery( 'UPDATE _tmp_table SET id = 11 WHERE id = 10' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 11' );
		$this->assertNull( $result[0]->created_at );
		$this->assertNull( $result[0]->updated_at );
	}

	public function testColumnWithOnUpdateAndNoIdField() {
		// CREATE TABLE with ON UPDATE
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL,
				created_at timestamp NULL ON UPDATE CURRENT_TIMESTAMP
			);'
		);

		// on INSERT, no timestamps are expected
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('aaa')" );
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name = 'aaa'" );
		$this->assertNull( $result[0]->created_at );

		// on UPDATE, we expect timestamps in form YYYY-MM-DD HH:MM:SS
		$this->assertQuery( "UPDATE _tmp_table SET name = 'bbb' WHERE name = 'aaa'" );
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name = 'bbb'" );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->created_at );
	}

	public function testChangeColumnWithOnUpdate() {
		// CREATE TABLE with ON UPDATE
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id int(11) NOT NULL,
				created_at timestamp NULL
			);'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		// no ON UPDATE is set
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1)' );
		$this->assertQuery( 'UPDATE _tmp_table SET id = 2 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 2' );
		$this->assertNull( $result[0]->created_at );

		// CHANGE COLUMN to add ON UPDATE
		$this->assertQuery(
			'ALTER TABLE _tmp_table CHANGE COLUMN created_at created_at timestamp NULL ON UPDATE CURRENT_TIMESTAMP'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => 'on update CURRENT_TIMESTAMP',
				),
			),
			$results
		);

		// now, ON UPDATE SHOULD BE SET
		$this->assertQuery( 'UPDATE _tmp_table SET id = 3 WHERE id = 2' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 3' );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->created_at );

		// change column to remove ON UPDATE
		$this->assertQuery(
			'ALTER TABLE _tmp_table CHANGE COLUMN created_at created_at timestamp NULL'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);

		// now, no timestamp is expected
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (4)' );
		$this->assertQuery( 'UPDATE _tmp_table SET id = 5 WHERE id = 4' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE id = 5' );
		$this->assertNull( $result[0]->created_at );
	}

	public function testOnUpdateCurrentTimestamp(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				s VARCHAR(20),
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, 'a', '2000-01-01 00:00:00'),
				(2, 1, 'a', '2000-01-01 00:00:00'),
				(3, 1, 'a', '2000-01-01 00:00:00'),
				(4, 1, 'a', '2000-01-01 00:00:00'),
				(5, 1, 'a', '2000-01-01 00:00:00'),
				(6, 1, 'a', '2000-01-01 00:00:00'),
				(7, 1, 'a', '2000-01-01 00:00:00'),
				(8, 1, 'a', '2000-01-01 00:00:00'),
				(9, 1, 'a', '2000-01-01 00:00:00'),
				(10, 1, 'a', '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		// A changed value sets the current timestamp.
		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 1' );

		// An explicit value is saved.
		$this->assertQuery( "UPDATE t SET ts = '2001-01-01 00:00:00' WHERE id = 2" );

		// An update that changes nothing keeps the timestamp.
		$this->assertQuery( 'UPDATE t SET n = n WHERE id = 3' );

		// A value that is equal after type casting is not a change.
		$this->assertQuery( "UPDATE t SET n = '1' WHERE id = 4" );

		// Assigning the current timestamp prevents the automatic update.
		$this->assertQuery( 'UPDATE t SET n = 2, ts = ts WHERE id = 5' );

		// Assigning DEFAULT prevents the automatic update.
		$this->assertQuery( 'UPDATE t SET n = 2, ts = DEFAULT WHERE id = 6' );

		// A case-only change is a change.
		$this->assertQuery( "UPDATE t SET s = 'A' WHERE id = 7" );

		// A trailing space is a change.
		$this->assertQuery( "UPDATE t SET s = 'a ' WHERE id = 8" );

		// An unchanged string is not a change.
		$this->assertQuery( "UPDATE t SET s = 'a' WHERE id = 9" );

		// An explicit MySQL collation doesn't hide a case-only change.
		$this->assertQuery( "UPDATE t SET s = 'A' COLLATE utf8mb4_general_ci WHERE id = 10" );

		$this->assertSame(
			array(
				$now,
				'2001-01-01 00:00:00',
				'2000-01-01 00:00:00',
				'2000-01-01 00:00:00',
				'2000-01-01 00:00:00',
				null,
				$now,
				$now,
				'2000-01-01 00:00:00',
				$now,
			),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	/**
	 * @dataProvider onUpdateRandomAssignments
	 */
	public function testOnUpdateCurrentTimestampWithRandomAssignments( string $query ): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts1 TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP,
				ts2 DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(3, 0, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(4, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( $query );

		// MySQL's first four RAND(1) >= 0.5 values are 0, 1, 0, and 0.
		$this->assertSame( array( '0', '1', '0', '0' ), array_column( $this->assertQuery( 'SELECT n FROM t ORDER BY id' ), 'n' ) );
		$expected = array( $now, '2000-01-01 00:00:00', '2000-01-01 00:00:00', $now );
		$this->assertSame( $expected, $this->getOnUpdateTimestamps( 'SELECT ts1 FROM t ORDER BY id', $now ) );
		$this->assertSame( $expected, $this->getOnUpdateTimestamps( 'SELECT ts2 FROM t ORDER BY id', $now ) );
	}

	public static function onUpdateRandomAssignments(): array {
		return array(
			'update'                  => array( 'UPDATE t SET n = RAND(1) >= 0.5' ),
			'on duplicate key update' => array(
				'INSERT INTO t (id, n) VALUES (1, 0), (2, 0), (3, 0), (4, 0)
				ON DUPLICATE KEY UPDATE n = RAND(1) >= 0.5',
			),
		);
	}

	/**
	 * @dataProvider onUpdateCountedAssignments
	 */
	public function testOnUpdateCurrentTimestampEvaluatesAssignmentsOnce( string $query ): void {
		if ( str_contains( $query, 'JOIN' ) && version_compare( $this->engine->get_sqlite_version(), '3.33.0', '<' ) ) {
			$this->markTestSkipped( 'SQLite versions before 3.33.0 do not support UPDATE with FROM.' );
		}

		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts1 TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP,
				ts2 DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(2, 2, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(3, 3, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(4, 4, '2000-01-01 00:00:00', '2000-01-01 00:00:00')"
		);
		$this->assertQuery( 'CREATE TABLE t2 (id INT, n INT)' );
		$this->assertQuery( 'INSERT INTO t2 VALUES (1, 1), (2, 2), (3, 3)' );

		$calls    = array();
		$callback = static function ( $value ) use ( &$calls ) {
			$calls[] = $value;
			return 1 === $value ? 2 : $value;
		};
		if ( $this->sqlite instanceof Pdo\Sqlite ) {
			$this->sqlite->createFunction( 'on_update_test_probe', $callback, 1 );
		} else {
			$this->sqlite->sqliteCreateFunction( 'on_update_test_probe', $callback, 1 );
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( $query );
		$this->assertSame( array( 1, 2, 3 ), $calls );
		$this->assertSame( array( '2', '2', '3', '4' ), array_column( $this->assertQuery( 'SELECT n FROM t WHERE id <= 4 ORDER BY id' ), 'n' ) );
		$expected = array( $now, '2000-01-01 00:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00' );
		$this->assertSame( $expected, $this->getOnUpdateTimestamps( 'SELECT ts1 FROM t WHERE id <= 4 ORDER BY id', $now ) );
		$this->assertSame( $expected, $this->getOnUpdateTimestamps( 'SELECT ts2 FROM t WHERE id <= 4 ORDER BY id', $now ) );
	}

	public static function onUpdateCountedAssignments(): array {
		return array(
			'update'                  => array( 'UPDATE t SET n = on_update_test_probe(n) WHERE id < 4' ),
			'alias'                   => array( 'UPDATE t AS a SET a.n = on_update_test_probe(a.n) WHERE a.id < 4' ),
			'limit'                   => array( 'UPDATE t SET n = on_update_test_probe(n) ORDER BY id LIMIT 3' ),
			'join'                    => array( 'UPDATE t AS a JOIN t2 AS b ON a.id = b.id SET a.n = on_update_test_probe(b.n)' ),
			'on duplicate key update' => array(
				'INSERT INTO t (id, n) VALUES (1, 1), (2, 2), (3, 3), (5, 5)
				ON DUPLICATE KEY UPDATE n = on_update_test_probe(VALUES(n))',
			),
			'scalar subquery'         => array( 'UPDATE t SET n = (SELECT on_update_test_probe(n)) WHERE id < 4' ),
		);
	}

	public function testOnUpdateCurrentTimestampWithMultipleColumns(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts1 TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP,
				ts2 DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(3, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(4, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(5, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		// A changed value updates both columns.
		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 1' );

		// A changed ON UPDATE column updates the other one.
		$this->assertQuery( "UPDATE t SET ts1 = '2001-01-01 00:00:00' WHERE id = 2" );

		// An unchanged ON UPDATE column doesn't update the other one.
		$this->assertQuery( "UPDATE t SET ts1 = '2000-01-01 00:00:00' WHERE id = 3" );
		$this->assertQuery( 'UPDATE t SET ts1 = ts1 WHERE id = 4' );

		// A self-assignment prevents only the assigned column update.
		$this->assertQuery( 'UPDATE t SET n = 2, ts1 = ts1 WHERE id = 5' );

		$this->assertSame(
			array(
				$now,
				'2001-01-01 00:00:00',
				'2000-01-01 00:00:00',
				'2000-01-01 00:00:00',
				'2000-01-01 00:00:00',
			),
			$this->getOnUpdateTimestamps( 'SELECT ts1 FROM t ORDER BY id', $now )
		);
		$this->assertSame(
			array( $now, $now, '2000-01-01 00:00:00', '2000-01-01 00:00:00', $now ),
			$this->getOnUpdateTimestamps( 'SELECT ts2 FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithOnDuplicateKeyUpdate(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00'),
				(3, 1, '2000-01-01 00:00:00'),
				(4, 1, '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		// A changed value sets the current timestamp.
		$this->assertQuery( 'INSERT INTO t (id, n) VALUES (1, 2) ON DUPLICATE KEY UPDATE n = VALUES(n)' );

		// An update that changes nothing keeps the timestamp.
		$this->assertQuery( 'INSERT INTO t (id, n) VALUES (2, 1) ON DUPLICATE KEY UPDATE n = VALUES(n)' );

		// An explicit value is saved.
		$this->assertQuery( "INSERT INTO t VALUES (3, 2, '2001-01-01 00:00:00') ON DUPLICATE KEY UPDATE n = VALUES(n), ts = VALUES(ts)" );

		// A self-assignment prevents the automatic update.
		$this->assertQuery( 'INSERT INTO t (id, n) VALUES (4, 2) ON DUPLICATE KEY UPDATE n = VALUES(n), ts = ts' );

		// A new row doesn't get the current timestamp.
		$this->assertQuery( 'INSERT INTO t (id, n) VALUES (5, 1) ON DUPLICATE KEY UPDATE n = VALUES(n)' );

		$this->assertSame(
			array(
				$now,
				'2000-01-01 00:00:00',
				'2001-01-01 00:00:00',
				'2000-01-01 00:00:00',
				null,
			),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithDefaultValues(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts1 TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				ts2 TIMESTAMP NULL DEFAULT (NOW()) ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		// A changed value sets the current timestamp.
		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 1' );

		// An update that changes nothing keeps the timestamps.
		$this->assertQuery( 'UPDATE t SET n = 1 WHERE id = 2' );

		$this->assertSame(
			array( $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts1 FROM t ORDER BY id', $now )
		);
		$this->assertSame(
			array( $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts2 FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithAlterColumnDefault(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00'),
				(3, 1, '2000-01-01 00:00:00'),
				(4, 1, '2000-01-01 00:00:00')"
		);

		// An expression default adds DEFAULT_GENERATED to EXTRA.
		$this->assertQuery( 'ALTER TABLE t ALTER COLUMN ts SET DEFAULT (NOW())' );
		$this->assertQuery( "SELECT extra FROM information_schema.columns WHERE table_name = 't' AND column_name = 'ts'" );
		$this->assertSame( 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP', $this->last_result[0]->EXTRA );

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 1' );
		$this->assertQuery( 'UPDATE t SET n = 1 WHERE id = 2' );

		$this->assertQuery( 'ALTER TABLE t ALTER COLUMN ts DROP DEFAULT' );
		$this->assertQuery( "SELECT extra FROM information_schema.columns WHERE table_name = 't' AND column_name = 'ts'" );
		$this->assertSame( 'on update CURRENT_TIMESTAMP', $this->last_result[0]->EXTRA );

		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 3' );
		$this->assertQuery( 'UPDATE t SET n = 1 WHERE id = 4' );

		$this->assertSame(
			array( $now, '2000-01-01 00:00:00', $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampInTemporaryTable(): void {
		$this->assertQuery(
			'CREATE TEMPORARY TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( 'UPDATE t SET n = 2 WHERE id = 1' );
		$this->assertQuery( 'UPDATE t SET n = 1 WHERE id = 2' );

		$this->assertSame(
			array( $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithTableAlias(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( 'UPDATE t AS a SET a.n = 2 WHERE a.id = 1' );
		$this->assertQuery( 'UPDATE t AS a SET n = a.n WHERE a.id = 2' );

		$this->assertSame(
			array( $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithJoinedTables(): void {
		$sqlite_version = $this->engine->get_sqlite_version();
		if ( version_compare( $sqlite_version, '3.33.0', '<' ) ) {
			$this->markTestSkipped(
				sprintf( "SQLite version %s doesn't support UPDATE with FROM clause.", $sqlite_version )
			);
			return;
		}

		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT,
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery( 'CREATE TABLE t2 (id INT PRIMARY KEY, n INT, ts TIMESTAMP NULL)' );
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00'),
				(3, 1, '2000-01-01 00:00:00'),
				(4, 1, '2000-01-01 00:00:00')"
		);
		$this->assertQuery( 'INSERT INTO t2 VALUES (1, 5, NULL), (2, 1, NULL), (3, 5, NULL), (4, 1, NULL)' );

		$now = gmdate( 'Y-m-d H:i:s' );

		// Columns with the same names in both tables must not be ambiguous.
		$this->assertQuery( 'UPDATE t JOIN t2 ON t.id = t2.id SET t.n = t2.n WHERE t.id <= 2' );
		$this->assertQuery( 'UPDATE t AS a JOIN t2 AS b ON a.id = b.id SET a.n = b.n WHERE a.id > 2' );

		$this->assertSame(
			array( $now, '2000-01-01 00:00:00', $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testOnUpdateCurrentTimestampWithImplicitDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				n INT NOT NULL,
				ts TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO t VALUES
				(1, 0, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00')"
		);

		$now = gmdate( 'Y-m-d H:i:s' );

		// In non-strict mode, NULL is saved as an IMPLICIT DEFAULT value of 0.
		$this->assertQuery( 'UPDATE t SET n = NULL' );

		$this->assertSame(
			array( '2000-01-01 00:00:00', $now ),
			$this->getOnUpdateTimestamps( 'SELECT ts FROM t ORDER BY id', $now )
		);
	}

	public function testAlterTableWithColumnFirstAndAfter() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				id int(11) NOT NULL,
				name varchar(20) NOT NULL default ''
			);"
		);

		// ADD COLUMN with FIRST
		$this->assertQuery(
			"ALTER TABLE _tmp_table ADD COLUMN new_first_column VARCHAR(255) NOT NULL DEFAULT '' FIRST"
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_first_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);

		// ADD COLUMN with AFTER
		$this->assertQuery(
			"ALTER TABLE _tmp_table ADD COLUMN new_column VARCHAR(255) NOT NULL DEFAULT '' AFTER id"
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_first_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);

		// CHANGE with FIRST
		$this->assertQuery(
			"ALTER TABLE _tmp_table CHANGE id id int(11) NOT NULL DEFAULT '0' FIRST"
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_first_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);

		// CHANGE with AFTER
		$this->assertQuery(
			"ALTER TABLE _tmp_table CHANGE id id int(11) NOT NULL DEFAULT '0' AFTER name"
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_first_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new_column',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testAlterTableWithMultiColumnFirstAndAfter() {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id int(11) NOT NULL
			);'
		);

		// ADD COLUMN
		$this->assertQuery(
			'ALTER TABLE _tmp_table
			ADD COLUMN new1 varchar(255) NOT NULL,
			ADD COLUMN new2 varchar(255) NOT NULL FIRST,
			ADD COLUMN new3 varchar(255) NOT NULL AFTER new1'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new1',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new2',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new3',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);

		// CHANGE
		$this->assertQuery(
			'ALTER TABLE _tmp_table
			CHANGE new1 new1 int(11) NOT NULL FIRST,
			CHANGE new2 new2 int(11) NOT NULL,
			CHANGE new3 new3 int(11) NOT NULL AFTER new2'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new1',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new2',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'new3',
					'Type'    => 'int(11)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testAlterTableAddIndex() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL default ''
			);"
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table ADD INDEX name (name);' );
		$this->assertSame( 0, $result );

		// Verify that the index was created in the information schema.
		$this->assertQuery( 'SHOW INDEX FROM _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Table'         => '_tmp_table',
					'Non_unique'    => '1',
					'Key_name'      => 'name',
					'Seq_in_index'  => '1',
					'Column_name'   => 'name',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
			),
			$results
		);

		// Verify that the index is defined in the SQLite.
		$result = $this->engine
			->execute_sqlite_query( "PRAGMA index_list('_tmp_table')" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => '_tmp_table__name',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testAlterTableAddUniqueIndex() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL default ''
			);"
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table ADD UNIQUE INDEX name (name(20));' );
		$this->assertSame( 0, $result );

		// Verify that the index was created in the information schema.
		$this->assertQuery( 'SHOW INDEX FROM _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Table'         => '_tmp_table',
					'Non_unique'    => '0',
					'Key_name'      => 'name',
					'Seq_in_index'  => '1',
					'Column_name'   => 'name',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => '20',
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
			),
			$results
		);

		// Verify that the index is defined in the SQLite.
		$result = $this->engine
			->execute_sqlite_query( "PRAGMA index_list('_tmp_table')" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => '_tmp_table__name',
				'unique'  => '1',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testAlterTableAddFulltextIndex() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				name varchar(20) NOT NULL default ''
			);"
		);

		$result = $this->assertQuery( 'ALTER TABLE _tmp_table ADD FULLTEXT INDEX name (name);' );
		$this->assertSame( 0, $result );

		// Verify that the index was created in the information schema.
		$this->assertQuery( 'SHOW INDEX FROM _tmp_table;' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Table'         => '_tmp_table',
					'Non_unique'    => '1',
					'Key_name'      => 'name',
					'Seq_in_index'  => '1',
					'Column_name'   => 'name',
					'Collation'     => null,
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'FULLTEXT',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
			),
			$results
		);

		// Verify that the index is defined in the SQLite.
		$result = $this->engine
			->execute_sqlite_query( "PRAGMA index_list('_tmp_table')" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => '_tmp_table__name',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testAlterTableAddIndexWithOrder(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value VARCHAR(255))' );
		$this->assertQuery( 'ALTER TABLE t ADD INDEX idx_value (value DESC)' );

		// Verify that the order was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'D', $result[0]->Collation );

		// Verify that the order is included in the CREATE TABLE statement.
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertCount( 1, $result );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  `value` varchar(255) DEFAULT NULL,',
					'  KEY `idx_value` (`value` DESC)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		// Verify that the order is defined in the SQLite index.
		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_xinfo('t__idx_value') WHERE cid != -1" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seqno' => '0',
				'cid'   => '1',
				'name'  => 'value',
				'desc'  => '1',
				'coll'  => 'NOCASE',
				'key'   => '1',
			),
			$result[0]
		);
	}

	/**
	 * @dataProvider alterColumnDefaultTableVariants
	 */
	public function testAlterColumnDefaults( string $temporary, string $column_keyword ): void {
		$this->assertQuery( "CREATE $temporary TABLE t (id INT, n INT NOT NULL DEFAULT 1, v VARCHAR(10) DEFAULT 'x')" );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( "ALTER TABLE t ALTER $column_keyword n SET DEFAULT 5" );
		$this->assertQuery( "ALTER TABLE t ALTER $column_keyword v DROP DEFAULT" );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );

		$result = $this->assertQuery( 'SELECT * FROM t ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id' => '1',
					'n'  => '1',
					'v'  => 'x',
				),
				(object) array(
					'id' => '2',
					'n'  => '5',
					'v'  => null,
				),
			),
			$result
		);

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( "`n` int NOT NULL DEFAULT '5'", $result[0]->{'Create Table'} );
		$this->assertStringContainsString( '`v` varchar(10) DEFAULT NULL', $result[0]->{'Create Table'} );

		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertSame( '5', $result[1]->Default );
		$this->assertNull( $result[2]->Default );

		$this->assertQuery( "ALTER TABLE t ALTER $column_keyword n DROP DEFAULT" );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( "`n` int NOT NULL,\n", $result[0]->{'Create Table'} );
		$this->assertQueryError(
			'INSERT INTO t (id) VALUES (3)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.n'
		);
	}

	public static function alterColumnDefaultTableVariants(): array {
		return array(
			'permanent with COLUMN'    => array( '', 'COLUMN' ),
			'permanent without COLUMN' => array( '', '' ),
			'temporary with COLUMN'    => array( 'TEMPORARY', 'COLUMN' ),
			'temporary without COLUMN' => array( 'TEMPORARY', '' ),
		);
	}

	/**
	 * @dataProvider alterColumnDefaultValues
	 */
	public function testAlterColumnDefaultValues(
		string $type,
		string $default_clause,
		?string $stored_default,
		?string $inserted_value,
		string $shown_default,
		string $extra = ''
	): void {
		$this->assertQuery( "CREATE TABLE t (id INT, value $type COMMENT 'keep')" );
		$metadata_query = "SELECT * FROM information_schema.columns WHERE table_schema = 'wp' AND table_name = 't' AND column_name = 'value'";
		$original       = $this->assertQuery( $metadata_query )[0];

		$this->assertQuery( "ALTER TABLE t ALTER COLUMN value SET DEFAULT $default_clause" );
		$expected                 = clone $original;
		$expected->COLUMN_DEFAULT = $stored_default;
		$expected->EXTRA          = $extra;
		$this->assertEquals( array( $expected ), $this->assertQuery( $metadata_query ) );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( "`value` $type DEFAULT $shown_default COMMENT 'keep'", $result[0]->{'Create Table'} );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT value FROM t WHERE id = 1' );
		$this->assertSame( $inserted_value, $result[0]->value );

		$this->assertQuery( 'ALTER TABLE t ALTER value DROP DEFAULT' );
		$this->assertEquals( array( $original ), $this->assertQuery( $metadata_query ) );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT value FROM t ORDER BY id' );
		$this->assertSame( $inserted_value, $result[0]->value );
		$this->assertNull( $result[1]->value );
	}

	public static function alterColumnDefaultValues(): array {
		return array(
			'integer'            => array( 'int', '5', '5', '5', "'5'" ),
			'wrapped integer'    => array( 'int', '((+5))', '5', '5', "'5'" ),
			'negative integer'   => array( 'int', '-5', '-5', '-5', "'-5'" ),
			'positive integer'   => array( 'int', '+5', '5', '5', "'5'" ),
			'decimal'            => array( 'decimal(5,2)', '-1.25', '-1.25', '-1.25', "'-1.25'" ),
			'true'               => array( 'int', 'TRUE', '1', '1', "'1'" ),
			'false'              => array( 'int', 'FALSE', '0', '0', "'0'" ),
			'null'               => array( 'int', 'NULL', null, null, 'NULL' ),
			'empty string'       => array( 'varchar(50)', "''", '', '', "''" ),
			'quoted string'      => array( 'varchar(50)', "'it''s a test'", "it's a test", "it's a test", "'it''s a test'" ),
			'unicode string'     => array( 'varchar(50)', "'Příliš 🙂'", 'Příliš 🙂', 'Příliš 🙂', "'Příliš 🙂'" ),
			'bit number'         => array( 'bit(4)', '5', "b'101'", '5', "b'101'" ),
			'bit signed number'  => array( 'bit(4)', '+5', "b'101'", '5', "b'101'" ),
			'bit literal'        => array( 'bit(4)', "b'0101'", "b'101'", '5', "b'101'" ),
			'bit hex literal'    => array( 'bit(4)', "x'05'", "b'101'", '5', "b'101'" ),
			'bit true'           => array( 'bit(4)', 'TRUE', "b'1'", '1', "b'1'" ),
			'bit false'          => array( 'bit(4)', 'FALSE', "b'0'", '0', "b'0'" ),
			'datetime'           => array( 'datetime', "'2026-10-22 12:34:56'", '2026-10-22 12:34:56', '2026-10-22 12:34:56', "'2026-10-22 12:34:56'" ),
			'numeric expression' => array( 'int', '(1 + 2)', '1 + 2', '3', '(1 + 2)', 'DEFAULT_GENERATED' ),
			'string expression'  => array( 'varchar(50)', "(CONCAT('a', 'b'))", "CONCAT('a' , 'b')", 'ab', "(CONCAT('a' , 'b'))", 'DEFAULT_GENERATED' ),
		);
	}

	public function testAlterColumnDefaultReplacesExpressionAndPreservesExtra(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)' );
		$this->assertQuery( "ALTER TABLE t ALTER value SET DEFAULT '2000-01-01 00:00:00'" );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertSame( '2000-01-01 00:00:00', $result[1]->Default );
		$this->assertSame( 'on update CURRENT_TIMESTAMP', $result[1]->Extra );

		$this->assertQuery( 'ALTER TABLE t ALTER value SET DEFAULT (NOW())' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertSame( 'NOW()', $result[1]->Default );
		$this->assertSame( 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP', $result[1]->Extra );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT value FROM t' );
		$this->assertRegExp( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result[0]->value );
		$this->assertQuery( 'ALTER TABLE t ALTER value DROP DEFAULT' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertNull( $result[1]->Default );
		$this->assertSame( 'on update CURRENT_TIMESTAMP', $result[1]->Extra );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT value FROM t WHERE id = 2' );
		$this->assertNull( $result[0]->value );
		$this->assertQuery( 'UPDATE t SET id = 3 WHERE id = 2' );
		$result = $this->assertQuery( 'SELECT value FROM t WHERE id = 3' );
		$this->assertRegExp( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result[0]->value );
	}

	public function testAlterColumnDefaultsWithMultipleActions(): void {
		$this->assertQuery( "CREATE TABLE t (id INT, n INT DEFAULT 1, v VARCHAR(10) DEFAULT 'x')" );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( 'ALTER TABLE t ALTER COLUMN N SET DEFAULT 5, ALTER v DROP DEFAULT, ALTER id SET VISIBLE, ADD added INT DEFAULT 9' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT * FROM t ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'n'     => '1',
					'v'     => 'x',
					'added' => '9',
				),
				(object) array(
					'id'    => '2',
					'n'     => '5',
					'v'     => null,
					'added' => '9',
				),
			),
			$result
		);
	}

	public function testAlterColumnDefaultsOnShadowingTemporaryTable(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value INT DEFAULT 1)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE t (id INT, value INT DEFAULT 2)' );
		$this->assertQuery( 'ALTER TABLE t ALTER value SET DEFAULT 3' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT value FROM t' );
		$this->assertSame( '3', $result[0]->value );
		$this->assertQuery( 'DROP TEMPORARY TABLE t' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT value FROM t' );
		$this->assertSame( '1', $result[0]->value );
	}

	public function testAlterColumnDefaultWithQuotedIdentifiers(): void {
		$this->assertQuery( 'CREATE TABLE `table``name` (`column``name` INT DEFAULT 1, id INT)' );
		$this->assertQuery( 'ALTER TABLE `table``name` ALTER `column``name` SET DEFAULT NULL' );
		$this->assertQuery( 'INSERT INTO `table``name` (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM `table``name`' );
		$this->assertNull( $result[0]->{'column`name'} );

		$this->assertQuery( 'ALTER TABLE `table``name` ALTER `column``name` SET DEFAULT (1 + 2)' );
		$this->assertQuery( 'ALTER TABLE `table``name` ALTER `column``name` SET DEFAULT (3 + 4)' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM `table``name`' );
		$this->assertSame( '3 + 4', $result[0]->Default );
		$this->assertSame( 'DEFAULT_GENERATED', $result[0]->Extra );
		$this->assertQuery( 'INSERT INTO `table``name` (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT * FROM `table``name` WHERE `column``name` IS NOT NULL' );
		$this->assertSame( '7', $result[0]->{'column`name'} );
	}

	/**
	 * @dataProvider alterColumnDefaultNullValues
	 */
	public function testAlterColumnDefaultRejectsNullOnNotNullColumn( string $default_clause ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value INT NOT NULL DEFAULT 1)' );
		$original = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertQueryError(
			"ALTER TABLE t ALTER id SET DEFAULT 5, ALTER value SET DEFAULT $default_clause",
			"SQLSTATE[42000]: Syntax error or access violation: 1067 Invalid default value for 'value'"
		);
		$this->assertEquals( $original, $this->assertQuery( 'SHOW CREATE TABLE t' ) );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT value FROM t' )[0]->value );

		$this->assertQuery( "ALTER TABLE t ALTER id SET DEFAULT $default_clause" );
		$this->assertNull( $this->assertQuery( 'SHOW COLUMNS FROM t' )[0]->Default );
	}

	public static function alterColumnDefaultNullValues(): array {
		return array( array( 'NULL' ), array( '(NULL)' ), array( '((NULL))' ), array( '(+NULL)' ) );
	}

	/**
	 * @dataProvider alterAutoIncrementDefaultActions
	 */
	public function testAlterColumnDefaultRejectsAutoIncrementColumn( string $action, string $temporary ): void {
		$this->assertQuery( "CREATE $temporary TABLE t (id INT PRIMARY KEY AUTO_INCREMENT, value INT DEFAULT 1)" );
		$this->assertQuery( 'INSERT INTO t (value) VALUES (1)' );
		$columns      = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$create_table = $this->assertQuery( 'SHOW CREATE TABLE t' );

		$this->assertQueryError(
			"ALTER TABLE t ALTER value SET DEFAULT 5, ALTER id $action",
			'SET DEFAULT and DROP DEFAULT on AUTO_INCREMENT columns are not supported.'
		);
		$this->assertEquals( $columns, $this->assertQuery( 'SHOW COLUMNS FROM t' ) );
		$this->assertEquals( $create_table, $this->assertQuery( 'SHOW CREATE TABLE t' ) );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t (value) VALUES (2)' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'value' => '1',
				),
				(object) array(
					'id'    => '2',
					'value' => '1',
				),
				(object) array(
					'id'    => '3',
					'value' => '2',
				),
			),
			$this->assertQuery( 'SELECT * FROM t ORDER BY id' )
		);
	}

	public static function alterAutoIncrementDefaultActions(): array {
		return array(
			'literal'                => array( 'SET DEFAULT 10', '' ),
			'parenthesized literal'  => array( 'SET DEFAULT (10)', '' ),
			'nested literal'         => array( 'SET DEFAULT ((10))', '' ),
			'unary plus'             => array( 'SET DEFAULT (+10)', '' ),
			'numeric string'         => array( "SET DEFAULT '10'", '' ),
			'null'                   => array( 'SET DEFAULT NULL', '' ),
			'parenthesized null'     => array( 'SET DEFAULT (NULL)', '' ),
			'expression'             => array( 'SET DEFAULT (1 + 2)', '' ),
			'drop default'           => array( 'DROP DEFAULT', '' ),
			'temporary set default'  => array( 'SET DEFAULT 10', 'TEMPORARY' ),
			'temporary drop default' => array( 'DROP DEFAULT', 'TEMPORARY' ),
		);
	}

	public function testAlterColumnDefaultRollsBackInvalidDefault(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value BIT(4) DEFAULT 1)' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$original = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertQueryError(
			"ALTER TABLE t ALTER id SET DEFAULT 5, ALTER value SET DEFAULT 'invalid'",
			"SQLSTATE[42000]: Syntax error or access violation: 1067 Invalid default value for 'value'"
		);
		$this->assertEquals( $original, $this->assertQuery( 'SHOW CREATE TABLE t' ) );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT value FROM t ORDER BY id' );
		$this->assertEquals( array( (object) array( 'value' => '1' ), (object) array( 'value' => '1' ) ), $result );
	}

	/**
	 * @dataProvider alterMissingColumnDefaultActions
	 */
	public function testAlterMissingTableDefault( string $action ): void {
		$error = "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'wp.missing' doesn't exist";
		foreach ( array( 'missing', '`wp`.`missing`' ) as $table ) {
			$this->assertQueryError( "ALTER TABLE $table ALTER id $action", $error );
			$this->assertSame( array( '42S02', 1146, "Table 'wp.missing' doesn't exist" ), $this->engine->errorInfo() );
		}

		$this->assertQuery( 'CREATE TEMPORARY TABLE missing (id INT DEFAULT 1)' );
		$this->assertQuery( "ALTER TABLE missing ALTER id $action" );
		$this->assertQuery( 'DROP TEMPORARY TABLE missing' );
		$this->assertQueryError( "ALTER TABLE missing ALTER id $action", $error );
	}

	/**
	 * @dataProvider alterMissingColumnDefaultActions
	 */
	public function testAlterMissingColumnDefault( string $action ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT DEFAULT 1)' );
		$this->assertQueryError(
			"ALTER TABLE t ALTER id SET DEFAULT 5, ALTER missing $action",
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing' in 't'"
		);
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertSame( '1', $result[0]->Default );
	}

	public static function alterMissingColumnDefaultActions(): array {
		return array(
			array( 'SET DEFAULT 1' ),
			array( 'DROP DEFAULT' ),
		);
	}

	/**
	 * @dataProvider alterColumnDefaultWithOtherColumnActions
	 */
	public function testAlterColumnDefaultWithOtherColumnActions( string $actions, string $column_name, ?string $expected_default ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value INT DEFAULT 1)' );
		$this->assertQuery( 'ALTER TABLE t ' . $actions );
		$defaults = array_column( $this->assertQuery( 'SHOW COLUMNS FROM t' ), 'Default', 'Field' );
		$this->assertSame( $expected_default, $defaults[ $column_name ] );
	}

	public static function alterColumnDefaultWithOtherColumnActions(): array {
		// The actions are applied in order. MySQL rejects these statements with error 1054.
		return array(
			'added column'       => array( 'ADD added INT, ALTER added SET DEFAULT 5', 'added', '5' ),
			'modified column'    => array( 'MODIFY value INT DEFAULT 2, ALTER value SET DEFAULT 5', 'value', '5' ),
			'later modification' => array( 'ALTER value SET DEFAULT 5, MODIFY value INT DEFAULT 2', 'value', '2' ),
			'new column name'    => array( 'CHANGE value renamed INT, ALTER renamed SET DEFAULT 5', 'renamed', '5' ),
			'repeated default'   => array( 'ALTER value SET DEFAULT 5, ALTER VALUE SET DEFAULT 6', 'value', '6' ),
			'later drop default' => array( 'ALTER value SET DEFAULT 5, ALTER value DROP DEFAULT', 'value', null ),
			'visibility change'  => array( 'ALTER value SET INVISIBLE, ALTER value SET DEFAULT 5', 'value', '5' ),
		);
	}

	/**
	 * @dataProvider alterColumnDefaultOnRemovedColumnActions
	 */
	public function testAlterColumnDefaultOnRemovedColumn( string $actions ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value INT DEFAULT 1)' );
		$original = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertQueryError(
			'ALTER TABLE t ' . $actions,
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'value' in 't'"
		);
		$this->assertEquals( $original, $this->assertQuery( 'SHOW CREATE TABLE t' ) );
	}

	public static function alterColumnDefaultOnRemovedColumnActions(): array {
		return array(
			'renamed column' => array( 'CHANGE value renamed INT, ALTER value SET DEFAULT 5' ),
			'dropped column' => array( 'DROP value, ALTER value SET DEFAULT 5' ),
		);
	}

	public function testAlterTableModifyColumn() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default '',
				lastname varchar(20) NOT NULL default '',
				KEY composite (name, lastname),
				UNIQUE KEY name (name)
			);"
		);
		// Insert a record
		$result = $this->assertQuery( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (1, 'Johnny', 'Appleseed');" );
		$this->assertEquals( 1, $result );

		// Primary key violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (1, 'Mike', 'Pearseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID', $error );

		// Unique constraint violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (2, 'Johnny', 'Appleseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.name', $error );

		// Rename the "name" field to "firstname":
		$result = $this->query( "ALTER TABLE _tmp_table CHANGE column name firstname varchar(50) NOT NULL default 'mark';" );
		$this->assertSame( 0, $result );

		// Confirm the original data is still there:
		$result = $this->query( 'SELECT * FROM _tmp_table;' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 1, $result[0]->ID );
		$this->assertEquals( 'Johnny', $result[0]->firstname );
		$this->assertEquals( 'Appleseed', $result[0]->lastname );

		// Confirm the primary key is intact:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, lastname) VALUES (1, 'Mike', 'Pearseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID', $error );

		// Confirm the unique key is intact:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, lastname) VALUES (2, 'Johnny', 'Appleseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.firstname', $error );

		// Confirm the autoincrement still works:
		$result = $this->query( "INSERT INTO _tmp_table (firstname, lastname) VALUES ('John', 'Doe');" );
		$this->assertEquals( true, $result );
		$result = $this->query( "SELECT * FROM _tmp_table WHERE firstname='John';" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 2, $result[0]->ID );
	}


	public function testAlterTableModifyColumnWithSkippedColumnKeyword() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default '',
				lastname varchar(20) NOT NULL default '',
				KEY composite (name, lastname),
				UNIQUE KEY name (name)
			);"
		);
		// Insert a record
		$result = $this->assertQuery( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (1, 'Johnny', 'Appleseed');" );
		$this->assertEquals( 1, $result );

		// Primary key violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (1, 'Mike', 'Pearseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID', $error );

		// Unique constraint violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (2, 'Johnny', 'Appleseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.name', $error );

		// Rename the "name" field to "firstname":
		$result = $this->query( "ALTER TABLE _tmp_table CHANGE name firstname varchar(50) NOT NULL default 'mark';" );
		$this->assertSame( 0, $result );

		// Confirm the original data is still there:
		$result = $this->query( 'SELECT * FROM _tmp_table;' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 1, $result[0]->ID );
		$this->assertEquals( 'Johnny', $result[0]->firstname );
		$this->assertEquals( 'Appleseed', $result[0]->lastname );

		// Confirm the primary key is intact:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, lastname) VALUES (1, 'Mike', 'Pearseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID', $error );

		// Confirm the unique key is intact:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, lastname) VALUES (2, 'Johnny', 'Appleseed')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.firstname', $error );

		// Confirm the autoincrement still works:
		$result = $this->query( "INSERT INTO _tmp_table (firstname, lastname) VALUES ('John', 'Doe');" );
		$this->assertEquals( true, $result );
		$result = $this->query( "SELECT * FROM _tmp_table WHERE firstname='John';" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 2, $result[0]->ID );
	}

	public function testAlterTableModifyColumnWithHyphens() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_dbdelta_test2 (
				`foo-bar` varchar(255) DEFAULT NULL
			)'
		);
		$this->assertSame( 0, $result );

		$result = $this->assertQuery(
			'ALTER TABLE wptests_dbdelta_test2 CHANGE COLUMN `foo-bar` `foo-bar` text DEFAULT NULL'
		);
		$this->assertSame( 0, $result );

		$result = $this->assertQuery( 'DESCRIBE wptests_dbdelta_test2;' );
		$this->assertNotFalse( $result );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'foo-bar',
					'Type'    => 'text',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$result
		);
	}

	public function testAlterTableModifyColumnComplexChange() {
		$result = $this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER NOT NULL,
				name varchar(20) NOT NULL default '',
				lastname varchar(20) default '',
				date_as_string varchar(20) default '',
				PRIMARY KEY (ID, name)
			);"
		);
		$this->assertSame( 0, $result );

		// Add a unique index
		$result = $this->assertQuery(
			'ALTER TABLE _tmp_table ADD UNIQUE INDEX "test_unique_composite" (name, lastname);'
		);
		$this->assertSame( 0, $result );

		// Add a regular index
		$result = $this->assertQuery(
			'ALTER TABLE _tmp_table ADD INDEX "test_regular" (lastname);'
		);
		$this->assertSame( 0, $result );

		// Confirm the table is well-behaved so far:

		// Insert a few records
		$result = $this->assertQuery(
			"
			INSERT INTO _tmp_table (ID, name, lastname, date_as_string)
			VALUES
				(1, 'Johnny', 'Appleseed', '2002-01-01 12:53:13'),
				(2, 'Mike', 'Foo', '2003-01-01 12:53:13'),
				(3, 'Kate', 'Bar', '2004-01-01 12:53:13'),
				(4, 'Anna', 'Pear', '2005-01-01 12:53:13')
			;"
		);
		$this->assertEquals( 4, $result );

		// Primary key violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name) VALUES (1, 'Johnny')" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID, _tmp_table.name', $error );

		// Unique constraint violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (5, 'Kate', 'Bar');" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.name, _tmp_table.lastname', $error );

		// No constraint violation:
		$result = $this->query( "INSERT INTO _tmp_table (ID, name, lastname) VALUES (5, 'Joanna', 'Bar');" );
		$this->assertEquals( 1, $result );

		// Now – let's change a few columns:
		$result = $this->query( 'ALTER TABLE _tmp_table CHANGE COLUMN name firstname varchar(20)' );
		$this->assertSame( 0, $result );

		$result = $this->query( 'ALTER TABLE _tmp_table CHANGE COLUMN date_as_string datetime datetime NOT NULL' );
		$this->assertSame( 0, $result );

		// Finally, let's confirm our data is intact and the table is still well-behaved:
		$result = $this->query( 'SELECT * FROM _tmp_table ORDER BY ID;' );
		$this->assertCount( 5, $result );
		$this->assertEquals( 1, $result[0]->ID );
		$this->assertEquals( 'Johnny', $result[0]->firstname );
		$this->assertEquals( 'Appleseed', $result[0]->lastname );
		$this->assertEquals( '2002-01-01 12:53:13', $result[0]->datetime );

		// Primary key violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, datetime) VALUES (1, 'Johnny', '2010-01-01 12:53:13');" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.ID, _tmp_table.firstname', $error );

		// Unique constraint violation:
		$error = '';
		try {
			$this->query( "INSERT INTO _tmp_table (ID, firstname, lastname, datetime) VALUES (6, 'Kate', 'Bar', '2010-01-01 12:53:13');" );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.firstname, _tmp_table.lastname', $error );

		// No constraint violation:
		$result = $this->query( "INSERT INTO _tmp_table (ID, firstname, lastname, datetime) VALUES (6, 'Sophie', 'Bar', '2010-01-01 12:53:13');" );
		$this->assertEquals( 1, $result );
	}

	public function testCaseInsensitiveUniqueIndex() {
		$result = $this->query(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default '',
				lastname varchar(20) NOT NULL default '',
				KEY name (name),
				UNIQUE KEY uname (name),
				UNIQUE KEY last (lastname)
			);"
		);
		$this->assertSame( 0, $result );

		$result1 = $this->query( "INSERT INTO _tmp_table (name, lastname) VALUES ('first', 'last');" );
		$this->assertEquals( 1, $result1 );

		$result1 = $this->query( 'SELECT COUNT(*) num FROM _tmp_table;' );
		$this->assertEquals( 1, $result1[0]->num );

		// Unique keys should be case-insensitive:
		$error = '';
		try {
			$this->assertQuery(
				"INSERT INTO _tmp_table (name, lastname) VALUES ('FIRST', 'LAST' )"
			);
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed', $error );

		$result1 = $this->query( 'SELECT COUNT(*) num FROM _tmp_table;' );
		$this->assertEquals( 1, $result1[0]->num );

		// Unique keys should be case-insensitive:
		$result1 = $this->assertQuery(
			"INSERT IGNORE INTO _tmp_table (name) VALUES ('FIRST');"
		);

		self::assertEquals( 0, $result1 );

		$result2 = $this->last_result;
		$this->assertEquals( 0, $result2 );

		$result1 = $this->query( 'SELECT COUNT(*)num FROM _tmp_table;' );
		$this->assertEquals( 1, $result1[0]->num );

		// Unique keys should be case-insensitive:
		$result2 = $this->assertQuery(
			"INSERT INTO _tmp_table (name, lastname) VALUES ('FIRSTname', 'LASTname' );"
		);

		$this->assertEquals( 1, $result2 );

		$result1 = $this->query( 'SELECT COUNT(*) num FROM _tmp_table;' );
		$this->assertEquals( 2, $result1[0]->num );
	}

	public function testOnDuplicateUpdate() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default '',
				UNIQUE KEY myname (name)
			);"
		);

		$result1 = $this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('first');" );
		$this->assertEquals( 1, $result1 );

		$result2 = $this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('FIRST') ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);" );
		$this->assertEquals( 1, $result2 );

		$this->assertQuery( 'SELECT * FROM _tmp_table;' );
		$this->assertCount( 1, $this->last_result );
		$this->assertEquals(
			array(
				(object) array(
					'name' => 'FIRST',
					'ID'   => 1,
				),
			),
			$this->last_result
		);
	}

	public function testTruncatesInvalidDates() {
		$this->assertQuery( "SET sql_mode = ''" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-01-01 14:24:12');" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-31-01 14:24:12');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 2, $results );
		$this->assertEquals( '2022-01-01 14:24:12', $results[0]->option_value );
		$this->assertEquals( '0000-00-00 00:00:00', $results[1]->option_value );
	}

	/**
	 * Test NO_ZERO_DATE SQL mode behavior.
	 *
	 * MySQL reference (https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_date):
	 *
	 *   "The NO_ZERO_DATE mode affects whether the server permits '0000-00-00' as a valid date.
	 *    Its effect also depends on whether strict SQL mode is enabled.
	 *    - If this mode is not enabled, '0000-00-00' is permitted and inserts produce no warning.
	 *    - If this mode is enabled, '0000-00-00' is permitted but produces a warning.
	 *    - If this mode and strict mode are both enabled, '0000-00-00' is not permitted
	 *      and inserts produce an error, unless IGNORE is also given."
	 */
	public function testZeroDateAcceptedWhenNoZeroDateModeIsOff() {
		// With NO_ZERO_DATE disabled, '0000-00-00 00:00:00' should be accepted.
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('0000-00-00 00:00:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->option_value );
	}

	/**
	 * Test that zero dates are rejected in strict mode when NO_ZERO_DATE is active.
	 *
	 * MySQL reference (https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_date):
	 *
	 *   "If this mode and strict mode are both enabled, '0000-00-00' is not
	 *    permitted and inserts produce an error."
	 */
	public function testZeroDateRejectedWhenNoZeroDateAndStrictModeAreOn() {
		// Default modes include both NO_ZERO_DATE and STRICT_TRANS_TABLES.
		$this->assertQueryError(
			"INSERT INTO _dates (option_value) VALUES ('0000-00-00 00:00:00');",
			"Incorrect datetime value: '0000-00-00 00:00:00'"
		);
	}

	/**
	 * Test that zero dates are accepted (with warning) when NO_ZERO_DATE is on
	 * but strict mode is off.
	 *
	 * MySQL reference (https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_date):
	 *
	 *   "If this mode is enabled, '0000-00-00' is permitted but produces a warning."
	 */
	public function testZeroDateAcceptedWhenNoZeroDateOnButStrictModeOff() {
		$this->assertQuery( "SET sql_mode = 'NO_ZERO_DATE'" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('0000-00-00 00:00:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->option_value );
	}

	/**
	 * Test that zero dates work with the DATE column type too.
	 */
	public function testZeroDateAcceptedForDateColumn() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery(
			'CREATE TABLE _date_test (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				col_date DATE NOT NULL
			);'
		);

		$this->assertQuery( "INSERT INTO _date_test (col_date) VALUES ('0000-00-00');" );

		$this->assertQuery( 'SELECT * FROM _date_test;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00', $results[0]->col_date );
	}

	/**
	 * Test NO_ZERO_IN_DATE SQL mode behavior.
	 *
	 * MySQL reference (https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_in_date):
	 *
	 *   "The NO_ZERO_IN_DATE mode affects whether the server permits dates in
	 *    which the year part is nonzero but the month or day part is 0. (This
	 *    mode affects dates such as '2010-00-01' or '2010-01-00', but not
	 *    '0000-00-00'. To control whether the server permits '0000-00-00',
	 *    use the NO_ZERO_DATE mode.)
	 *    - If this mode is not enabled, dates with zero parts are permitted
	 *      and inserts produce no warning.
	 *    - If this mode is enabled, dates with zero parts are inserted as
	 *      '0000-00-00' and produce a warning.
	 *    - If this mode and strict mode are both enabled, dates with zero parts
	 *      are not permitted and inserts produce an error."
	 */
	public function testZeroInDateAcceptedWhenNoZeroInDateModeIsOff() {
		// Disable NO_ZERO_IN_DATE but keep strict mode on.
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-00-15 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-01-00 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-00-00 00:00:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( '2020-00-15 00:00:00', $results[0]->option_value );
		$this->assertEquals( '2020-01-00 00:00:00', $results[1]->option_value );
		$this->assertEquals( '2020-00-00 00:00:00', $results[2]->option_value );
	}

	/**
	 * Test that dates with zero parts are rejected in strict mode when
	 * NO_ZERO_IN_DATE is active.
	 */
	public function testZeroInDateRejectedWhenNoZeroInDateAndStrictModeAreOn() {
		// Default modes include both NO_ZERO_IN_DATE and STRICT_TRANS_TABLES.
		$this->assertQueryError(
			"INSERT INTO _dates (option_value) VALUES ('2020-00-15 00:00:00');",
			"Incorrect datetime value: '2020-00-15 00:00:00'"
		);
	}

	/**
	 * Test that dates with zero parts get stored as '0000-00-00 00:00:00'
	 * when NO_ZERO_IN_DATE is on but strict mode is off.
	 *
	 * MySQL reference (https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_in_date):
	 *
	 *   "If this mode is enabled, dates with zero parts are inserted as
	 *    '0000-00-00' and produce a warning."
	 */
	public function testZeroInDateBecomesZeroDateWhenNoZeroInDateOnButStrictOff() {
		$this->assertQuery( "SET sql_mode = 'NO_ZERO_IN_DATE'" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-00-15 00:00:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->option_value );
	}

	/**
	 * Test that all modes disabled allows both zero dates and zero-in-dates.
	 */
	public function testBothZeroDateModesDisabledAcceptsAll() {
		$this->assertQuery( "SET sql_mode = ''" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('0000-00-00 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-00-15 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-01-00 00:00:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->option_value );
		$this->assertEquals( '2020-00-15 00:00:00', $results[1]->option_value );
		$this->assertEquals( '2020-01-00 00:00:00', $results[2]->option_value );
	}

	/**
	 * Test that valid dates still work correctly regardless of zero date modes.
	 */
	public function testValidDatesWorkWithZeroDateModes() {
		// Default modes (NO_ZERO_DATE + STRICT_TRANS_TABLES).
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-01-15 14:30:00');" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2022-01-15 14:30:00', $results[0]->option_value );
	}

	/**
	 * Test zero date handling in UPDATE statements.
	 */
	public function testZeroDateInUpdate() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-01-15 14:30:00');" );
		$this->assertQuery( "UPDATE _dates SET option_value = '0000-00-00 00:00:00';" );

		$this->assertQuery( 'SELECT * FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->option_value );
	}

	/**
	 * Test that zero dates are rejected in UPDATE when NO_ZERO_DATE and strict mode are on.
	 */
	public function testZeroDateInUpdateRejectedWhenNoZeroDateAndStrictModeAreOn() {
		// Default modes include both NO_ZERO_DATE and STRICT_TRANS_TABLES.
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-01-15 14:30:00');" );
		$this->assertQueryError(
			"UPDATE _dates SET option_value = '0000-00-00 00:00:00';",
			"Incorrect datetime value: '0000-00-00 00:00:00'"
		);
	}

	/**
	 * Test that dates with zero parts are rejected in UPDATE when
	 * NO_ZERO_IN_DATE and strict mode are on.
	 */
	public function testZeroInDateInUpdateRejectedWhenNoZeroInDateAndStrictModeAreOn() {
		// Default modes include both NO_ZERO_IN_DATE and STRICT_TRANS_TABLES.
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2022-01-15 14:30:00');" );
		$this->assertQueryError(
			"UPDATE _dates SET option_value = '2020-00-15 00:00:00';",
			"Incorrect datetime value: '2020-00-15 00:00:00'"
		);
	}

	/**
	 * Test that stored zero dates can be selected and compared.
	 *
	 * In MySQL, zero dates are regular values for reads — they can appear in
	 * WHERE, ORDER BY, and comparisons regardless of the current SQL mode.
	 */
	public function testSelectZeroDatesComparison() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('zero', '0000-00-00 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('real', '2022-01-15 14:30:00');" );

		// Zero dates compare as less than real dates.
		$this->assertQuery( "SELECT option_name FROM _dates WHERE option_value < '2000-01-01 00:00:00' ORDER BY option_value;" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'zero', $results[0]->option_name );

		// Equality match on zero date.
		$this->assertQuery( "SELECT option_name FROM _dates WHERE option_value = '0000-00-00 00:00:00';" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'zero', $results[0]->option_name );
	}

	/**
	 * Test ORDER BY with a mix of zero and non-zero dates.
	 */
	public function testSelectZeroDatesOrderBy() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('b', '2022-06-01 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('a', '0000-00-00 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('c', '2023-01-01 00:00:00');" );

		$this->assertQuery( 'SELECT option_name FROM _dates ORDER BY option_value ASC;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( 'a', $results[0]->option_name );
		$this->assertEquals( 'b', $results[1]->option_name );
		$this->assertEquals( 'c', $results[2]->option_name );
	}

	/**
	 * Test that zero-in-dates stored in the database can be read back
	 * and filtered in SELECT statements.
	 */
	public function testSelectZeroInDates() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('zero-month', '2020-00-15 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('zero-day', '2020-01-00 00:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('normal', '2020-01-15 00:00:00');" );

		// All three rows are readable.
		$this->assertQuery( 'SELECT option_name, option_value FROM _dates ORDER BY option_value ASC;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( '2020-00-15 00:00:00', $results[0]->option_value );
		$this->assertEquals( '2020-01-00 00:00:00', $results[1]->option_value );
		$this->assertEquals( '2020-01-15 00:00:00', $results[2]->option_value );

		// Filtering by a zero-in-date value works.
		$this->assertQuery( "SELECT option_name FROM _dates WHERE option_value = '2020-00-15 00:00:00';" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'zero-month', $results[0]->option_name );
	}

	/**
	 * Test date functions on zero dates — YEAR(), MONTH(), DAY() all return 0.
	 */
	public function testDateFunctionsOnZeroDates() {
		$this->assertQuery( "SET sql_mode = 'STRICT_TRANS_TABLES'" );

		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('zero', '0000-00-00 00:00:00');" );

		$this->assertQuery( 'SELECT YEAR(option_value) as y, MONTH(option_value) as m, DAY(option_value) as d FROM _dates;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 0, $results[0]->y );
		$this->assertEquals( 0, $results[0]->m );
		$this->assertEquals( 0, $results[0]->d );
	}

	public function testDefaultSqlModeDoesNotIncludeNoAutoValueOnZero() {
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertStringNotContainsString( 'NO_AUTO_VALUE_ON_ZERO', strtoupper( $results[0]->mode ) );
	}

	public function testSqlModesUseCanonicalBitmapOrder() {
		$this->assertQuery(
			"SET sql_mode = 'no_engine_substitution,only_full_group_by,strict_all_tables,only_full_group_by'"
		);

		$this->assertTrue( $this->engine->is_sql_mode_active( 'ONLY_FULL_GROUP_BY' ) );
		$this->assertTrue( $this->engine->is_sql_mode_active( 'strict_all_tables' ) );
		$this->assertTrue( $this->engine->is_sql_mode_active( 'NO_ENGINE_SUBSTITUTION' ) );
		$this->assertFalse( $this->engine->is_sql_mode_active( 'STRICT_TRANS_TABLES' ) );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame(
			'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION',
			$this->last_result[0]->mode
		);
	}

	public function testSqlModesAcceptNumericBitmap() {
		$bitmap = self::SQL_MODE_REAL_AS_FLOAT
			| self::SQL_MODE_PIPES_AS_CONCAT
			| self::SQL_MODE_TIME_TRUNCATE_FRACTIONAL;
		$this->assertQuery( "SET sql_mode = $bitmap" );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame(
			'REAL_AS_FLOAT,PIPES_AS_CONCAT,TIME_TRUNCATE_FRACTIONAL',
			$this->last_result[0]->mode
		);
	}

	public function testMySQL8PreservesNotUsedSqlModeBit() {
		$this->assertQuery( "SET sql_mode = 'NOT_USED'" );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'NOT_USED', $this->last_result[0]->mode );

		$this->assertQuery( 'SET sql_mode = ' . self::SQL_MODE_NOT_USED );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'NOT_USED', $this->last_result[0]->mode );
	}

	public function testMySQL57PreservesUnnamedSqlModeBit() {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => 50744,
			)
		);

		// MySQL 5.7 serializes its unnamed bit 4 through a "," name-table placeholder.
		$this->assertQuery( 'SET sql_mode = ' . self::SQL_MODE_NOT_USED );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( ',', $this->last_result[0]->mode );
		$this->assertFalse( $this->engine->is_sql_mode_active( 'NOT_USED' ) );
	}

	public function testSqlModeValidationUsesEmulatedMySQLVersion() {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => 50744,
			)
		);

		$this->assertQuery( "SET sql_mode = 'POSTGRESQL,NO_AUTO_CREATE_USER'" );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'POSTGRESQL,NO_AUTO_CREATE_USER', $this->last_result[0]->mode );

		$time_truncate_fractional = self::SQL_MODE_TIME_TRUNCATE_FRACTIONAL;
		foreach (
			array(
				array( "SET sql_mode = 'TIME_TRUNCATE_FRACTIONAL'", 'TIME_TRUNCATE_FRACTIONAL' ),
				array( "SET sql_mode = $time_truncate_fractional", (string) $time_truncate_fractional ),
			) as $invalid_sql_mode
		) {
			$exception = null;
			try {
				$this->query( $invalid_sql_mode[0] );
			} catch ( WP_MySQL_On_SQLite_Exception $e ) {
				$exception = $e;
			}

			$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
			$this->assertSame(
				sprintf(
					"SQLSTATE[42000]: Syntax error or access violation: 1231 Variable 'sql_mode' can't be set to the value of '%s'",
					$invalid_sql_mode[1]
				),
				$exception->getMessage()
			);
			$this->assertSame( '42000', $exception->getCode() );
		}

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'POSTGRESQL,NO_AUTO_CREATE_USER', $this->last_result[0]->mode );
	}

	public function testMySQL57RejectsNotUsedSqlModeName() {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => 50744,
			)
		);

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionCode( '42000' );
		$this->expectExceptionMessage(
			"SQLSTATE[42000]: Syntax error or access violation: 1231 Variable 'sql_mode' can't be set to the value of 'NOT_USED'"
		);

		$this->query( "SET sql_mode = 'NOT_USED'" );
	}

	public function testRemovedSqlModeBitmapThrowsMySQLError() {
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );

		$bitmap    = self::SQL_MODE_ANSI_QUOTES | self::SQL_MODE_POSTGRESQL | self::SQL_MODE_ORACLE;
		$exception = null;
		try {
			$this->query( "SET sql_mode = $bitmap" );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame(
			'SQLSTATE[HY000]: General error: 3899 sql_mode=0x00000300 is not supported.',
			$exception->getMessage()
		);
		$this->assertSame( 'HY000', $exception->getCode() );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'ANSI_QUOTES', $this->last_result[0]->mode );
	}

	public function testSqlModeDefaultRestoresDefaultBitmap() {
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'SET sql_mode = DEFAULT' );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		// Keep the expectation independent so accidental changes to the driver default fail this test.
		$this->assertSame(
			'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',
			$this->last_result[0]->mode
		);
	}

	public function testSqlModeDefaultUsesEmulatedMySQLVersion() {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => 50744,
			)
		);

		$expected_modes = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( $expected_modes, $this->last_result[0]->mode );

		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'SET sql_mode = DEFAULT' );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( $expected_modes, $this->last_result[0]->mode );
	}

	/**
	 * @dataProvider invalidSqlModeValues
	 */
	public function testInvalidSqlModeValueThrowsMySQLError( string $query, string $invalid_value ) {
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );

		$exception = null;
		try {
			$this->query( $query );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame(
			sprintf(
				"SQLSTATE[42000]: Syntax error or access violation: 1231 Variable 'sql_mode' can't be set to the value of '%s'",
				$invalid_value
			),
			$exception->getMessage()
		);
		$this->assertSame( '42000', $exception->getCode() );

		// A rejected assignment must not change the active modes.
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'ANSI_QUOTES', $this->last_result[0]->mode );
	}

	public function invalidSqlModeValues(): array {
		$unknown_sql_mode_bit = self::UNKNOWN_SQL_MODE_BIT;

		return array(
			'unknown mode'              => array( "SET sql_mode = 'FOOBAR'", 'FOOBAR' ),
			'ON keyword'                => array( 'SET sql_mode = ON', 'ON' ),
			'quoted OFF'                => array( "SET sql_mode = 'OFF'", 'OFF' ),
			'quoted DEFAULT'            => array( "SET sql_mode = 'DEFAULT'", 'DEFAULT' ),
			'mode removed in MySQL 8.0' => array( "SET sql_mode = 'POSTGRESQL'", 'POSTGRESQL' ),
			'mixed valid and invalid'   => array( "SET sql_mode = 'ERROR_FOR_DIVISION_BY_ZERO,FOOBAR,IGNORE_SPACE'", 'FOOBAR' ),
			'invalid among empty modes' => array( "SET sql_mode = ',,,,FOOBAR,,,,,'", 'FOOBAR' ),
			'leading mode whitespace'   => array( "SET sql_mode = 'ANSI_QUOTES, NO_ENGINE_SUBSTITUTION'", ' NO_ENGINE_SUBSTITUTION' ),
			'trailing mode whitespace'  => array( "SET sql_mode = 'ANSI_QUOTES ,NO_ENGINE_SUBSTITUTION'", 'ANSI_QUOTES ' ),
			'whitespace-only mode'      => array( "SET sql_mode = 'ANSI_QUOTES, ,NO_ENGINE_SUBSTITUTION'", ' ' ),
			'null'                      => array( 'SET sql_mode = NULL', 'NULL' ),
			'negative bitmap'           => array( 'SET sql_mode = -1', '-1' ),
			'unsupported bitmap bit'    => array( "SET sql_mode = $unknown_sql_mode_bit", (string) $unknown_sql_mode_bit ),
		);
	}

	public function testSqlModeAllowsEmptyListComponents() {
		$this->assertQuery( "SET sql_mode = ',,,,ONLY_FULL_GROUP_BY,,,'" );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'ONLY_FULL_GROUP_BY', $this->last_result[0]->mode );
	}

	public function testSqlModeIgnoresSpacesAtEndOfValue() {
		$this->assertQuery( "SET sql_mode = 'ONLY_FULL_GROUP_BY   '" );

		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( 'ONLY_FULL_GROUP_BY', $this->last_result[0]->mode );

		$this->assertQuery( "SET sql_mode = '   '" );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$this->assertSame( '', $this->last_result[0]->mode );
	}

	public function testSqlModeRejectsIncorrectValueType() {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionCode( '42000' );
		$this->expectExceptionMessage(
			"SQLSTATE[42000]: Syntax error or access violation: 1232 Incorrect argument type to variable 'sql_mode'"
		);

		$this->query( 'SET sql_mode = 0.5' );
	}

	public function testAutoIncrementZeroAdvancesSequenceByDefault() {
		// Default SQL modes do not include NO_AUTO_VALUE_ON_ZERO.
		// Values like 0 and '0' should behave like NULL and advance the sequence.
		$this->assertQuery(
			"INSERT INTO _options (ID, option_name, option_value) VALUES (0, 'a', '1');"
		);
		$this->assertQuery(
			"INSERT INTO _options (ID, option_name, option_value) VALUES ('0', 'b', '2');"
		);
		$this->assertQuery(
			"INSERT INTO _options (ID, option_name, option_value) VALUES (NULL, 'c', '3');"
		);

		$this->assertQuery( 'SELECT ID, option_name FROM _options ORDER BY ID;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( 1, $results[0]->ID );
		$this->assertEquals( 'a', $results[0]->option_name );
		$this->assertEquals( 2, $results[1]->ID );
		$this->assertEquals( 'b', $results[1]->option_name );
		$this->assertEquals( 3, $results[2]->ID );
		$this->assertEquals( 'c', $results[2]->option_name );
	}

	public function testAutoIncrementZeroAdvancesSequenceForAllInsertShapes() {
		// INSERT ... SET
		$this->assertQuery( "INSERT INTO _options SET ID = 0, option_name = 'set', option_value = '1';" );

		// INSERT ... SELECT
		$this->assertQuery( "INSERT INTO _options (ID, option_name, option_value) SELECT 0, 'select', '2';" );

		// REPLACE ... VALUES
		$this->assertQuery( "REPLACE INTO _options (ID, option_name, option_value) VALUES ('0', 'replace', '3');" );

		$this->assertQuery( 'SELECT ID, option_name FROM _options ORDER BY ID;' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( 1, $results[0]->ID );
		$this->assertEquals( 2, $results[1]->ID );
		$this->assertEquals( 3, $results[2]->ID );
	}

	public function testNoAutoValueOnZeroSqlMode() {
		$this->assertQuery( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );

		// Literal 0 and '0' are stored as-is. Only NULL generates a value.
		$this->assertQuery(
			"INSERT INTO _options (ID, option_name, option_value) VALUES (0, 'a', '1');"
		);

		$this->assertQuery( "SELECT ID FROM _options WHERE option_name = 'a';" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 0, $results[0]->ID );

		$this->assertQuery(
			"INSERT INTO _options (ID, option_name, option_value) VALUES (NULL, 'b', '2');"
		);
		$this->assertQuery( "SELECT ID FROM _options WHERE option_name = 'b';" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 1, $results[0]->ID );
	}

	public function testDoubleQuotesAreStringLiteralsByDefault() {
		$this->assertQuery( 'SELECT "hello" AS greeting;' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'hello', $results[0]->greeting );
	}

	public function testAnsiQuotesTreatsDoubleQuotesAsIdentifiers() {
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );

		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('alpha', 'one');"
		);

		$this->assertQuery( 'SELECT "option_name" AS "name" FROM _options WHERE "option_value" = \'one\';' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'alpha', $results[0]->name );
	}

	public function testAnsiQuotesAllowsDoubleQuotedIdentifiersInDdl() {
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );

		// Double quotes within the column name are escaped by doubling them.
		$this->assertQuery( 'CREATE TABLE "table with spaces" ("column with ""quotes"" in name" INTEGER);' );
		$this->assertQuery( 'INSERT INTO "table with spaces" ("column with ""quotes"" in name") VALUES (42);' );
		$this->assertQuery( 'SELECT "column with ""quotes"" in name" FROM "table with spaces";' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 42, $results[0]->{'column with "quotes" in name'} );
	}

	public function testCompositeAnsiModeEnablesAnsiQuotes() {
		$this->assertQuery( "SET sql_mode = 'ANSI'" );

		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('alpha', 'one');"
		);

		$this->assertQuery( 'SELECT "option_name" AS "name" FROM _options WHERE "option_value" = \'one\';' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'alpha', $results[0]->name );
	}

	public function testCompositeAnsiModeExpandsToComponentModes() {
		$this->assertQuery( "SET sql_mode = 'ANSI'" );

		// The composite ANSI mode is retained alongside its component modes.
		$this->assertTrue( $this->engine->is_sql_mode_active( 'ANSI' ) );
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$results = $this->last_result;
		$this->assertSame(
			'REAL_AS_FLOAT,PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ONLY_FULL_GROUP_BY,ANSI',
			$results[0]->mode
		);
	}

	public function testCompositeAnsiModeExpandsAlongsideOtherModes() {
		$this->assertQuery( "SET sql_mode = 'NO_ENGINE_SUBSTITUTION,STRICT_ALL_TABLES,ANSI'" );

		// The expanded modes are returned in MySQL's canonical bitmask order.
		$this->assertQuery( 'SELECT @@sql_mode AS mode;' );
		$results = $this->last_result;
		$this->assertSame(
			'REAL_AS_FLOAT,PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ONLY_FULL_GROUP_BY,ANSI,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION',
			$results[0]->mode
		);
	}

	/**
	 * @dataProvider compositeTraditionalModeValues
	 */
	public function testCompositeTraditionalModeExpandsToComponentModes(
		int $mysql_version,
		string $value,
		string $expected_modes
	): void {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => $mysql_version,
			)
		);

		$this->assertQuery( "SET sql_mode = 'ANSI'" );
		$this->assertQuery( "SET sql_mode = $value" );
		$this->assertQuery( 'SELECT @@sql_mode AS mode' );
		$this->assertSame( $expected_modes, $this->last_result[0]->mode );
		foreach ( explode( ',', $expected_modes ) as $mode ) {
			$this->assertTrue( $this->engine->is_sql_mode_active( $mode ), $mode );
		}
		$this->assertFalse( $this->engine->is_sql_mode_active( 'ANSI' ) );
		$this->assertFalse( $this->engine->is_sql_mode_active( 'ONLY_FULL_GROUP_BY' ) );

		// Reassigning the expanded value must preserve the same modes.
		$this->assertQuery( 'SET sql_mode = @@sql_mode' );
		$this->assertQuery( 'SELECT @@sql_mode AS mode' );
		$this->assertSame( $expected_modes, $this->last_result[0]->mode );

		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'SELECT @@sql_mode AS mode' );
		$this->assertSame( '', $this->last_result[0]->mode );
		foreach ( explode( ',', $expected_modes ) as $mode ) {
			$this->assertFalse( $this->engine->is_sql_mode_active( $mode ), $mode );
		}
	}

	public static function compositeTraditionalModeValues(): array {
		$mysql_80_modes = 'STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,TRADITIONAL,NO_ENGINE_SUBSTITUTION';
		$mysql_57_modes = 'STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,TRADITIONAL,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
		$versions       = array(
			50744 => $mysql_57_modes,
			80010 => $mysql_57_modes,
			80011 => $mysql_80_modes,
			80400 => $mysql_80_modes,
		);
		$values         = array(
			'name'                  => "'TRADITIONAL'",
			'identifier'            => 'TRADITIONAL',
			'lowercase and overlap' => "'traditional,STRICT_ALL_TABLES,TRADITIONAL'",
			'bitmap'                => (string) self::SQL_MODE_TRADITIONAL,
		);
		$cases          = array();
		foreach ( $versions as $version => $expected_modes ) {
			foreach ( $values as $name => $value ) {
				$cases[ "$version $name" ] = array( $version, $value, $expected_modes );
			}
		}
		return $cases;
	}

	public function testCompositeTraditionalModeExpandsAlongsideAnsi(): void {
		$values = array(
			"'TRADITIONAL,ANSI,STRICT_ALL_TABLES'",
			self::SQL_MODE_TRADITIONAL | self::SQL_MODE_ANSI,
		);
		foreach ( $values as $value ) {
			$this->assertQuery( "SET sql_mode = $value" );
			$this->assertQuery( 'SELECT @@sql_mode AS mode' );
			$this->assertSame(
				'REAL_AS_FLOAT,PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ONLY_FULL_GROUP_BY,ANSI,STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,TRADITIONAL,NO_ENGINE_SUBSTITUTION',
				$this->last_result[0]->mode
			);
		}
	}

	/**
	 * @dataProvider compositeTraditionalModeInvalidDates
	 */
	public function testCompositeTraditionalModeRejectsInvalidDates( string $value ): void {
		$this->assertQuery( "SET sql_mode = 'TRADITIONAL'" );
		$this->assertQuery( "INSERT INTO _dates (option_value) VALUES ('2020-01-15 00:00:00')" );
		$this->assertQueryError(
			"INSERT INTO _dates (option_value) VALUES ('$value')",
			"Incorrect datetime value: '$value'"
		);
		$this->assertQueryError(
			"UPDATE _dates SET option_value = '$value'",
			"Incorrect datetime value: '$value'"
		);
		$this->assertQuery( 'SELECT option_value FROM _dates' );
		$this->assertEquals( array( (object) array( 'option_value' => '2020-01-15 00:00:00' ) ), $this->last_result );
	}

	public static function compositeTraditionalModeInvalidDates(): array {
		return array(
			'zero date'    => array( '0000-00-00 00:00:00' ),
			'zero month'   => array( '2020-00-15 00:00:00' ),
			'zero day'     => array( '2020-01-00 00:00:00' ),
			'invalid date' => array( 'not-a-date' ),
		);
	}

	public function testCompositeTraditionalModeEnablesStrictMode(): void {
		$this->assertQuery( 'SET sql_mode = ' . self::SQL_MODE_TRADITIONAL );
		$this->assertQuery( 'CREATE TABLE t (id INT, value TEXT NOT NULL)' );
		$this->assertQueryError(
			'INSERT INTO t (id) VALUES (1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value'
		);
		$this->assertQuery( "INSERT INTO t (id, value) VALUES (1, 'initial-value')" );
		$this->assertQueryError(
			'UPDATE t SET value = NULL',
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value'
		);
		$this->assertQuery( 'SELECT value FROM t' );
		$this->assertSame( 'initial-value', $this->last_result[0]->value );

		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertQuery( 'SELECT value FROM t' );
		$this->assertSame( '', $this->last_result[0]->value );
	}

	public function testCaseInsensitiveSelect() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default ''
			);"
		);
		$this->assertQuery(
			"INSERT INTO _tmp_table (name) VALUES ('first');"
		);
		$this->assertQuery( "SELECT name FROM _tmp_table WHERE name = 'FIRST';" );
		$this->assertCount( 1, $this->last_result );
		$this->assertEquals(
			array(
				(object) array(
					'name' => 'first',
				),
			),
			$this->last_result
		);
	}

	public function testSelectBetweenDates() {
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('first', '2016-01-15T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('second', '2016-01-16T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('third', '2016-01-17T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('fourth', '2016-01-18T00:00:00Z');" );

		$this->assertQuery( "SELECT * FROM _dates WHERE option_value BETWEEN '2016-01-15T00:00:00Z' AND '2016-01-17T00:00:00Z' ORDER BY ID;" );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEquals( 'first', $results[0]->option_name );
		$this->assertEquals( 'second', $results[1]->option_name );
		$this->assertEquals( 'third', $results[2]->option_name );
	}

	public function testSelectFilterByDatesGtLt() {
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('first', '2016-01-15T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('second', '2016-01-16T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('third', '2016-01-17T00:00:00Z');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('fourth', '2016-01-18T00:00:00Z');" );

		$this->assertQuery(
			"
			SELECT * FROM _dates
			WHERE option_value > '2016-01-15 00:00:00'
			AND   option_value < '2016-01-17 00:00:00'
			ORDER BY ID
		"
		);
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'second', $results[0]->option_name );
	}

	public function testSelectFilterByNonPaddedDates() {
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('first', '2025-02-01 12:00:00');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('second', '2025-03-01 12:00:00');" );

		$this->assertQuery(
			"SELECT * FROM _dates
			WHERE option_value >= '2025-2-01 0:0:0'
			AND option_value <= '2025-2-28 23:59:59'"
		);
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'first', $results[0]->option_name );
	}

	public function testSelectFilterByDatesZeroHour() {
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('first', '2014-10-21 00:42:29');" );
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('second', '2014-10-21 01:42:29');" );

		$this->assertQuery(
			'
			SELECT * FROM _dates
			WHERE YEAR(option_value) = 2014
			AND   MONTHNUM(option_value) = 10
			AND   DAY(option_value) = 21
			AND   HOUR(option_value) = 0
			AND   MINUTE(option_value) = 42
		'
		);
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( 'first', $results[0]->option_name );
	}

	public function testCorrectlyInsertsDatesAndStrings() {
		$this->assertQuery( "INSERT INTO _dates (option_name, option_value) VALUES ('2016-01-15T00:00:00Z', '2016-01-15T00:00:00Z');" );

		$this->assertQuery( 'SELECT * FROM _dates' );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2016-01-15 00:00:00', $results[0]->option_value );
		if ( '2016-01-15T00:00:00Z' !== $results[0]->option_name ) {
			$this->markTestSkipped( 'A datetime-like string was rewritten to an SQLite format even though it was used as a text and not as a datetime.' );
		}
		$this->assertEquals( '2016-01-15T00:00:00Z', $results[0]->option_name );
	}

	public function testTransactionRollback() {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 1, $this->last_result );
		$this->assertQuery( 'ROLLBACK' );

		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 0, $this->last_result );
	}

	public function testTransactionCommit() {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 1, $this->last_result );
		$this->assertQuery( 'COMMIT' );

		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 1, $this->last_result );
	}

	public function testStartTransactionCommand() {
		$this->assertQuery( 'START TRANSACTION' );
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 1, $this->last_result );
		$this->assertQuery( 'ROLLBACK' );

		$this->assertQuery( 'SELECT * FROM _options;' );
		$this->assertCount( 0, $this->last_result );
	}

	public function testRepeatedTransactionCommands(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		// 1st BEGIN starts a transaction.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1);' );

		// 2nd BEGIN commits the previous transaction and starts a new one.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2);' );

		// ROLLBACK rolls back the 2nd transaction.
		$this->assertQuery( 'ROLLBACK' );
		$results = $this->assertQuery( 'SELECT * FROM t;' );
		$this->assertEquals( array( (object) array( 'id' => '1' ) ), $results );

		// Repeated ROLLBACK should do nothing.
		$this->assertQuery( 'ROLLBACK' );
		$results = $this->assertQuery( 'SELECT * FROM t;' );
		$this->assertEquals( array( (object) array( 'id' => '1' ) ), $results );
	}

	public function testCount() {
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('first');" );
		$this->assertQuery( "INSERT INTO _options (option_name) VALUES ('second');" );
		$this->assertQuery( 'SELECT COUNT(*) as count FROM _options;' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertSame( '2', $results[0]->count );
	}

	public function testUpdateDate() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);

		$this->assertQuery( 'SELECT option_value FROM _dates' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2003-05-27 10:08:48', $results[0]->option_value );

		$this->assertQuery(
			"UPDATE _dates SET option_value = DATE_SUB(option_value, INTERVAL '2' YEAR);"
		);

		$this->assertQuery( 'SELECT option_value FROM _dates' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2001-05-27 10:08:48', $results[0]->option_value );
	}

	public function testInsertDateLiteral() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);

		$this->assertQuery( 'SELECT option_value FROM _dates' );

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2003-05-27 10:08:48', $results[0]->option_value );
	}

	public function testSelectDate1() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2000-05-27 10:08:48');"
		);

		$this->assertQuery(
			'SELECT
			YEAR( _dates.option_value ) as year,
			MONTH( _dates.option_value ) as month,
			DAYOFMONTH( _dates.option_value ) as dayofmonth,
			MONTHNUM( _dates.option_value ) as monthnum,
			WEEKDAY( _dates.option_value ) as weekday,
			WEEK( _dates.option_value, 1 ) as week1,
			HOUR( _dates.option_value ) as hour,
			MINUTE( _dates.option_value ) as minute,
			SECOND( _dates.option_value ) as second
		FROM _dates'
		);

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '2000', $results[0]->year );
		$this->assertEquals( '5', $results[0]->month );
		$this->assertEquals( '27', $results[0]->dayofmonth );
		$this->assertEquals( '5', $results[0]->weekday );
		$this->assertEquals( '21', $results[0]->week1 );
		$this->assertEquals( '5', $results[0]->monthnum );
		$this->assertEquals( '10', $results[0]->hour );
		$this->assertEquals( '8', $results[0]->minute );
		$this->assertEquals( '48', $results[0]->second );
	}

	public function testSelectDate24HourFormat() {
		$this->assertQuery(
			"
			INSERT INTO _dates (option_name, option_value)
			VALUES
				('second', '2003-05-27 14:08:48'),
				('first', '2003-05-27 00:08:48');
		"
		);

		// HOUR(14:08) should yield 14 in the 24 hour format
		$this->assertQuery( "SELECT  HOUR( _dates.option_value ) as hour FROM _dates WHERE option_name = 'second'" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '14', $results[0]->hour );

		// HOUR(00:08) should yield 0 in the 24 hour format
		$this->assertQuery( "SELECT  HOUR( _dates.option_value ) as hour FROM _dates WHERE option_name = 'first'" );
		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0', $results[0]->hour );

		// Lookup by HOUR(00:08) = 0 should yield the right record
		$this->assertQuery(
			'SELECT  HOUR( _dates.option_value ) as hour FROM _dates
			WHERE HOUR(_dates.option_value) = 0 '
		);

		$results = $this->last_result;
		$this->assertCount( 1, $results );
		$this->assertEquals( '0', $results[0]->hour );
	}

	public function testSelectByDateFunctions() {
		$this->assertQuery(
			"
			INSERT INTO _dates (option_name, option_value)
			VALUES ('second', '2014-10-21 00:42:29');
		"
		);

		// HOUR(14:08) should yield 14 in the 24 hour format
		$this->assertQuery(
			'
			SELECT * FROM _dates WHERE
              year(option_value) = 2014
              AND monthnum(option_value) = 10
              AND day(option_value) = 21
              AND hour(option_value) = 0
              AND minute(option_value) = 42
		'
		);
		$results = $this->last_result;
		$this->assertCount( 1, $results );
	}

	public function testSelectByDateFormat() {
		$this->assertQuery(
			"
			INSERT INTO _dates (option_name, option_value)
			VALUES ('second', '2014-10-21 00:42:29');
		"
		);

		// HOUR(14:08) should yield 14 in the 24 hour format
		$this->assertQuery(
			"
			SELECT * FROM _dates WHERE DATE_FORMAT(option_value, '%H.%i') = 0.42
		"
		);
		$results = $this->last_result;
		$this->assertCount( 1, $results );
	}

	public function testInsertOnDuplicateKey() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default '',
				UNIQUE KEY name (name)
			);"
		);
		$result1 = $this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('first');" );
		$this->assertEquals( 1, $result1 );

		$result2 = $this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('FIRST') ON DUPLICATE KEY UPDATE name=VALUES(`name`);" );
		$this->assertEquals( 1, $result2 );

		$this->assertQuery( 'SELECT COUNT(*) as cnt FROM _tmp_table' );
		$results = $this->last_result;
		$this->assertEquals( 1, $results[0]->cnt );
	}

	public function testCreateTableCompositePk() {
		$this->assertQuery(
			'CREATE TABLE wptests_term_relationships (
				object_id bigint(20) unsigned NOT NULL default 0,
				term_taxonomy_id bigint(20) unsigned NOT NULL default 0,
				term_order int(11) NOT NULL default 0,
				PRIMARY KEY  (object_id,term_taxonomy_id),
				KEY term_taxonomy_id (term_taxonomy_id)
			   ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
		);
		$result = $this->query( 'INSERT INTO wptests_term_relationships VALUES (1,2,1),(1,3,2);' );
		$this->assertEquals( 2, $result );

		$this->expectExceptionMessage( 'UNIQUE constraint failed: wptests_term_relationships.object_id, wptests_term_relationships.term_taxonomy_id' );
		$this->query( 'INSERT INTO wptests_term_relationships VALUES (1,2,2),(1,3,1);' );
	}

	public function testDescribeAccurate() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_term_relationships (
				object_id bigint(20) unsigned NOT NULL default 0,
				term_taxonomy_id bigint(20) unsigned NOT NULL default 0,
				term_name varchar(11) NOT NULL default 0,
				PRIMARY KEY  (object_id,term_taxonomy_id),
				KEY term_taxonomy_id (term_taxonomy_id),
				KEY compound_key (object_id(20),term_taxonomy_id(20)),
				FULLTEXT KEY term_name (term_name)
			   ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
		);
		$this->assertNotFalse( $result );

		$result = $this->assertQuery( 'DESCRIBE wptests_term_relationships;' );
		$this->assertNotFalse( $result );

		$fields = $this->last_result;

		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'object_id',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'term_taxonomy_id',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'term_name',
					'Type'    => 'varchar(11)',
					'Null'    => 'NO',
					'Key'     => 'MUL',
					'Default' => '0',
					'Extra'   => '',
				),
			),
			$fields
		);
	}

	public function testAlterTableAddColumnChangesMySQLDataType() {
		$result = $this->assertQuery(
			'CREATE TABLE _test (
				object_id bigint(20) unsigned NOT NULL default 0
			)'
		);
		$this->assertNotFalse( $result );

		$result = $this->assertQuery( "ALTER TABLE `_test` ADD COLUMN object_name varchar(255) NOT NULL DEFAULT 'adb';" );
		$this->assertNotFalse( $result );

		$result = $this->assertQuery( 'DESCRIBE _test;' );
		$this->assertNotFalse( $result );
		$fields = $this->last_result;

		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'object_id',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '0',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'object_name',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'adb',
					'Extra'   => '',
				),
			),
			$fields
		);
	}
	public function testShowGrantsFor() {
		$result = $this->assertQuery( 'SHOW GRANTS FOR current_user();' );
		$this->assertEquals(
			$result,
			array(
				(object) array(
					'Grants for root@%' => 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, RELOAD, SHUTDOWN, PROCESS, FILE, REFERENCES, INDEX, ALTER, SHOW DATABASES, SUPER, CREATE TEMPORARY TABLES, LOCK TABLES, EXECUTE, REPLICATION SLAVE, REPLICATION CLIENT, CREATE VIEW, SHOW VIEW, CREATE ROUTINE, ALTER ROUTINE, CREATE USER, EVENT, TRIGGER, CREATE TABLESPACE, CREATE ROLE, DROP ROLE ON *.* TO `root`@`localhost` WITH GRANT OPTION',
				),
			)
		);
	}

	public function testShowIndex() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_term_relationships (
				object_id bigint(20) unsigned NOT NULL default 0,
				term_taxonomy_id bigint(20) unsigned NOT NULL default 0,
				term_name varchar(11) NOT NULL default 0,
				geom_col geometry NOT NULL,
				FULLTEXT KEY term_name_fulltext1 (term_name),
				FULLTEXT INDEX term_name_fulltext2 (`term_name`),
				SPATIAL KEY geom_col_spatial (geom_col),
				PRIMARY KEY  (object_id,term_taxonomy_id),
				KEY term_taxonomy_id (term_taxonomy_id),
				KEY compound_key (object_id,term_taxonomy_id)
			) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
		);
		$this->assertNotFalse( $result );

		$result = $this->assertQuery( 'SHOW INDEX FROM wptests_term_relationships;' );
		$this->assertNotFalse( $result );

		$this->assertEquals(
			array(
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '0',
					'Key_name'      => 'PRIMARY',
					'Seq_in_index'  => '1',
					'Column_name'   => 'object_id',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '0',
					'Key_name'      => 'PRIMARY',
					'Seq_in_index'  => '2',
					'Column_name'   => 'term_taxonomy_id',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'geom_col_spatial',
					'Seq_in_index'  => '1',
					'Column_name'   => 'geom_col',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => 32,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'SPATIAL',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'term_taxonomy_id',
					'Seq_in_index'  => '1',
					'Column_name'   => 'term_taxonomy_id',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'compound_key',
					'Seq_in_index'  => '1',
					'Column_name'   => 'object_id',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'compound_key',
					'Seq_in_index'  => '2',
					'Column_name'   => 'term_taxonomy_id',
					'Collation'     => 'A',
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'BTREE',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'term_name_fulltext1',
					'Seq_in_index'  => '1',
					'Column_name'   => 'term_name',
					'Collation'     => null,
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'FULLTEXT',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
				(object) array(
					'Table'         => 'wptests_term_relationships',
					'Non_unique'    => '1',
					'Key_name'      => 'term_name_fulltext2',
					'Seq_in_index'  => '1',
					'Column_name'   => 'term_name',
					'Collation'     => null,
					'Cardinality'   => '0',
					'Sub_part'      => null,
					'Packed'        => null,
					'Null'          => '',
					'Index_type'    => 'FULLTEXT',
					'Comment'       => '',
					'Index_comment' => '',
					'Visible'       => 'YES',
					'Expression'    => null,
				),
			),
			$this->last_result
		);

		// With WHERE clause.
		$this->assertQuery( "SHOW INDEX FROM wptests_term_relationships WHERE Key_name = 'PRIMARY'" );
		$actual = $this->last_result;
		$this->assertCount( 2, $actual );

		$this->assertQuery( 'SHOW INDEX FROM wptests_term_relationships WHERE Non_unique = 0' );
		$actual = $this->last_result;
		$this->assertCount( 2, $actual );

		$this->assertQuery( "SHOW INDEX FROM wptests_term_relationships WHERE Index_type = 'FULLTEXT'" );
		$actual = $this->last_result;
		$this->assertCount( 2, $actual );
	}

	public function testShowVarianles(): void {
		$this->assertQuery( 'SHOW VARIABLES' );
		$this->assertQuery( "SHOW VARIABLES LIKE 'version'" );
		$this->assertSame( 'version', $this->last_result[0]->Variable_name );
		$this->assertSame( '8.0.38-mysql-on-sqlite-' . SQLITE_DRIVER_VERSION, $this->last_result[0]->Value );
		$this->assertQuery( "SHOW VARIABLES LIKE 'version_comment'" );
		$this->assertSame( 'version_comment', $this->last_result[0]->Variable_name );
		$this->assertSame( 'MySQL on SQLite', $this->last_result[0]->Value );
		$this->assertQuery( "SHOW VARIABLES WHERE Variable_name = 'version'" );
		$this->assertSame( 'version', $this->last_result[0]->Variable_name );
		$this->assertSame( '8.0.38-mysql-on-sqlite-' . SQLITE_DRIVER_VERSION, $this->last_result[0]->Value );
		$this->assertQuery( 'SHOW GLOBAL VARIABLES' );
		$this->assertQuery( 'SHOW SESSION VARIABLES' );
	}

	public function testInsertOnDuplicateKeyCompositePk() {
		$result = $this->assertQuery(
			'CREATE TABLE wptests_term_relationships (
				object_id bigint(20) unsigned NOT NULL default 0,
				term_taxonomy_id bigint(20) unsigned NOT NULL default 0,
				term_order int(11) NOT NULL default 0,
				PRIMARY KEY  (object_id,term_taxonomy_id),
				KEY term_taxonomy_id (term_taxonomy_id)
			   ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
		);
		$this->assertNotFalse( $result );

		$result1 = $this->assertQuery( 'INSERT INTO wptests_term_relationships VALUES (1,2,1),(1,3,2);' );
		$this->assertEquals( 2, $result1 );

		$result2 = $this->assertQuery( 'INSERT INTO wptests_term_relationships VALUES (1,2,2),(1,3,1) ON DUPLICATE KEY UPDATE term_order = VALUES(term_order);' );
		$this->assertEquals( 2, $result2 );

		$this->assertQuery( 'SELECT COUNT(*) as cnt FROM wptests_term_relationships' );
		$results = $this->last_result;
		$this->assertEquals( 2, $results[0]->cnt );
	}

	public function testStringToFloatComparison() {
		$this->assertQuery( "SELECT ('00.42' = 0.4200) as cmp;" );
		$results = $this->last_result;
		if ( 1 !== $results[0]->cmp ) {
			$this->markTestSkipped( 'Comparing a string and a float returns true in MySQL. In SQLite, they\'re different. Skipping. ' );
		}
		$this->assertEquals( '1', $results[0]->cmp );

		$this->assertQuery( "SELECT (0+'00.42' = 0.4200) as cmp;" );
		$results = $this->last_result;
		$this->assertEquals( '1', $results[0]->cmp );
	}

	public function testZeroPlusStringToFloatComparison() {

		$this->assertQuery( "SELECT (0+'00.42' = 0.4200) as cmp;" );
		$results = $this->last_result;
		$this->assertEquals( '1', $results[0]->cmp );

		$this->assertQuery( "SELECT 0+'1234abcd' = 1234 as cmp;" );
		$results = $this->last_result;
		$this->assertEquals( '1', $results[0]->cmp );
	}

	public function testCalcFoundRows() {
		$result = $this->assertQuery(
			"CREATE TABLE wptests_dummy (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				user_login TEXT NOT NULL default ''
			);"
		);
		$this->assertNotFalse( $result );

		$result = $this->assertQuery(
			"INSERT INTO wptests_dummy (user_login) VALUES ('test1');"
		);
		$this->assertEquals( 1, $result );

		$result = $this->assertQuery(
			"INSERT INTO wptests_dummy (user_login) VALUES ('test2');"
		);
		$this->assertEquals( 1, $result );

		$result = $this->assertQuery(
			'SELECT SQL_CALC_FOUND_ROWS * FROM wptests_dummy ORDER BY ID LIMIT 1'
		);
		$this->assertNotFalse( $result );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'test1', $result[0]->user_login );

		$result = $this->assertQuery(
			'SELECT FOUND_ROWS()'
		);
		$this->assertEquals(
			array(
				(object) array(
					'FOUND_ROWS()' => '2',
				),
			),
			$result
		);
	}

	/**
	 * @dataProvider stringifyFetchesProvider
	 */
	public function testFoundRowsWithoutSqlCalcFoundRows( bool $stringify_fetches ): void {
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, $stringify_fetches );

		$this->assertQuery( 'DROP TABLE _dates' );
		$this->assertQuery( 'DROP TABLE _options' );

		// CREATE TABLE
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, value TEXT, INDEX idx_value (value))' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 0, $result[0]->{'FOUND_ROWS()'} );

		// INSERT
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1), (2), (3), (4), (5), (6), (7), (8), (9), (10), (11), (12)' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 0, $result[0]->{'FOUND_ROWS()'} );

		// SELECT
		$this->assertQuery( 'SELECT * FROM t' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 12, $result[0]->{'FOUND_ROWS()'} );

		// DESCRIBE
		$this->assertQuery( 'DESCRIBE t' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 2, $result[0]->{'FOUND_ROWS()'} );

		// SHOW COLLATION
		$this->assertQuery( 'SHOW COLLATION' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 8, $result[0]->{'FOUND_ROWS()'} );

		// SHOW DATABASES
		$this->assertQuery( 'SHOW DATABASES' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 2, $result[0]->{'FOUND_ROWS()'} );

		// SHOW COLUMNS
		$this->assertQuery( 'SHOW COLUMNS FROM t' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 2, $result[0]->{'FOUND_ROWS()'} );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 1, $result[0]->{'FOUND_ROWS()'} );

		// SHOW CREATE TABLE with non-existent table
		$this->assertQuery( 'SHOW CREATE TABLE non_existent_table' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 0, $result[0]->{'FOUND_ROWS()'} );

		// SHOW INDEX
		$this->assertQuery( 'SHOW INDEX FROM t' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 2, $result[0]->{'FOUND_ROWS()'} );

		// SHOW GRANTS
		$this->assertQuery( 'SHOW GRANTS' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 1, $result[0]->{'FOUND_ROWS()'} );

		// SHOW TABLE STATUS
		$r      = $this->assertQuery( 'SHOW TABLE STATUS' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 1, $result[0]->{'FOUND_ROWS()'} );

		// SHOW TABLES (with a two-digit count)
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertQuery( "CREATE TABLE t$i (id INT)" );
		}
		$this->assertQuery( 'SHOW TABLES' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 11, $result[0]->{'FOUND_ROWS()'} );

		// SHOW VARIABLES
		$this->assertQuery( 'SHOW VARIABLES' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals( 2, $result[0]->{'FOUND_ROWS()'} );
	}

	public function testComplexSelectBasedOnDates() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);

		$this->assertQuery(
			'SELECT SQL_CALC_FOUND_ROWS  _dates.ID
		FROM _dates
		WHERE YEAR( _dates.option_value ) = 2003 AND MONTH( _dates.option_value ) = 5 AND DAYOFMONTH( _dates.option_value ) = 27
		ORDER BY _dates.option_value DESC
		LIMIT 0, 10'
		);

		$results = $this->last_result;
		$this->assertCount( 1, $results );
	}

	public function testUpdateReturnValue() {
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', '2003-05-27 10:08:48');"
		);

		$return = $this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:48'"
		);
		$this->assertSame( 1, $return, 'UPDATE query did not return 1 when one row was changed' );

		$return = $this->assertQuery(
			"UPDATE _dates SET option_value = '2001-05-27 10:08:48'"
		);
		if ( 1 === $return ) {
			$this->markTestIncomplete(
				'SQLite UPDATE query returned 1 when no rows were changed. ' .
				'This is a database compatibility issue – MySQL would return 0 ' .
				'in the same scenario.'
			);
		}
		$this->assertSame( 0, $return, 'UPDATE query did not return 0 when no rows were changed' );
	}

	public function testOrderByField() {
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('User 0000019', 'second');"
		);
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('User 0000020', 'third');"
		);
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('User 0000018', 'first');"
		);

		$this->assertQuery( 'SELECT FIELD(option_name, "User 0000018", "User 0000019", "User 0000020") as sorting_order FROM _options ORDER BY FIELD(option_name, "User 0000018", "User 0000019", "User 0000020")' );

		$this->assertEquals(
			array(
				(object) array(
					'sorting_order' => '1',
				),
				(object) array(
					'sorting_order' => '2',
				),
				(object) array(
					'sorting_order' => '3',
				),
			),
			$this->last_result
		);

		$this->assertQuery( 'SELECT option_value FROM _options ORDER BY FIELD(option_name, "User 0000018", "User 0000019", "User 0000020")' );

		$this->assertEquals(
			array(
				(object) array(
					'option_value' => 'first',
				),
				(object) array(
					'option_value' => 'second',
				),
				(object) array(
					'option_value' => 'third',
				),
			),
			$this->last_result
		);
	}

	public function testFetchedDataIsStringified() {
		$this->assertQuery(
			"INSERT INTO _options (option_name, option_value) VALUES ('rss_0123456789abcdef0123456789abcdef', '1');"
		);

		$this->assertQuery( 'SELECT ID FROM _options' );

		$this->assertEquals(
			array(
				(object) array(
					'ID' => '1',
				),
			),
			$this->last_result
		);
	}

	public function testCreateTableQuery() {
		$this->assertQuery(
			<<<'QUERY'
            CREATE TABLE IF NOT EXISTS wptests_users (
                ID bigint(20) unsigned NOT NULL auto_increment,
                user_login varchar(60) NOT NULL default '',
                user_pass varchar(255) NOT NULL default '',
                user_nicename varchar(50) NOT NULL default '',
                user_email varchar(100) NOT NULL default '',
                user_url varchar(100) NOT NULL default '',
                user_registered datetime NOT NULL default '0000-00-00 00:00:00',
                user_activation_key varchar(255) NOT NULL default '',
                user_status int(11) NOT NULL default '0',
                display_name varchar(250) NOT NULL default '',
                PRIMARY KEY  (ID),
                KEY user_login_key (user_login),
                KEY user_nicename (user_nicename),
                KEY user_email (user_email)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci
QUERY
		);
		$this->assertQuery(
			<<<'QUERY'
            INSERT INTO wptests_users VALUES (1,'admin','$P$B5ZQZ5ZQZ5ZQZ5ZQZ5ZQZ5ZQZ5ZQZ5','admin','admin@localhost', '', '2019-01-01 00:00:00', '', 0, 'admin');
QUERY
		);
		$rows = $this->assertQuery( 'SELECT * FROM wptests_users' );
		$this->assertCount( 1, $rows );

		$this->assertQuery( 'SELECT SQL_CALC_FOUND_ROWS * FROM wptests_users' );
		$result = $this->assertQuery( 'SELECT FOUND_ROWS()' );
		$this->assertEquals(
			array(
				(object) array(
					'FOUND_ROWS()' => '1',
				),
			),
			$result
		);
	}

	public function testCreateTableIfNotExists(): void {
		$this->assertQuery(
			'CREATE TABLE t (ID INTEGER, name TEXT)'
		);
		$this->assertQuery(
			'CREATE TABLE IF NOT EXISTS t (ID INTEGER, name TEXT)'
		);

		$this->expectExceptionMessage( "Table 't' already exists" );
		$this->assertQuery(
			'CREATE TABLE t (ID INTEGER, name TEXT)'
		);
	}

	public function testCreateTemporaryTableIfNotExists(): void {
		$this->assertQuery(
			'CREATE TEMPORARY TABLE t (ID INTEGER, name TEXT)'
		);
		$this->assertQuery(
			'CREATE TEMPORARY TABLE IF NOT EXISTS t (ID INTEGER, name TEXT)'
		);

		$this->expectExceptionMessage( "Table 't' already exists" );
		$this->assertQuery(
			'CREATE TEMPORARY TABLE t (ID INTEGER, name TEXT)'
		);
	}

	public function testCreateTemporaryTableIfNotExistsAsFirstTemporaryTable(): void {
		// No temporary table exists in this session yet.
		$this->assertQuery(
			'CREATE TEMPORARY TABLE IF NOT EXISTS t (ID INTEGER, name TEXT)'
		);
		$this->assertQuery( "INSERT INTO t (ID, name) VALUES (1, 'a')" );

		// A repeated statement is a no-op and keeps the existing data,
		// also when the table name is cased differently.
		$this->assertQuery(
			'CREATE TEMPORARY TABLE IF NOT EXISTS t (ID INTEGER, name TEXT)'
		);
		$this->assertQuery(
			'CREATE TEMPORARY TABLE IF NOT EXISTS T (ID INTEGER, name TEXT)'
		);
		$result = $this->assertQuery( 'SELECT ID, name FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'ID'   => '1',
					'name' => 'a',
				),
			),
			$result
		);
	}

	public function testCreateTemporaryTableIfNotExistsWithStandardTableOfSameName(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT)' );

		// The standard table doesn't prevent creating the temporary table.
		$this->assertQuery( 'CREATE TEMPORARY TABLE IF NOT EXISTS t (b INT)' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'b', $result[0]->Field );

		// The standard table is unchanged.
		$this->assertQuery( 'DROP TEMPORARY TABLE t' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'a', $result[0]->Field );
	}

	public function testDropTemporaryTableIfExistsAsFirstTemporaryTable(): void {
		// No temporary table exists in this session yet.
		$this->assertQuery( 'DROP TEMPORARY TABLE IF EXISTS t' );

		// A standard table with the same name is not dropped.
		$this->assertQuery( 'CREATE TABLE t (a INT)' );
		$this->assertQuery( 'DROP TEMPORARY TABLE IF EXISTS t' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'a', $result[0]->Field );
	}

	public function testDropTemporaryTableAsFirstTemporaryTable(): void {
		// No temporary table exists in this session yet.
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "Table 'temp.t' doesn't exist" );
		$this->assertQuery( 'DROP TEMPORARY TABLE t' );
	}

	public function testTranslatesComplexDelete() {
		$this->sqlite->query(
			"CREATE TABLE wptests_dummy (
				ID INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
				user_login TEXT NOT NULL default '',
				option_name TEXT NOT NULL default '',
				option_value TEXT NOT NULL default ''
			);"
		);
		$this->sqlite->query(
			"INSERT INTO wptests_dummy (user_login, option_name, option_value) VALUES ('admin', '_transient_timeout_test', '1675963960');"
		);
		$this->sqlite->query(
			"INSERT INTO wptests_dummy (user_login, option_name, option_value) VALUES ('admin', '_transient_test', '1675963960');"
		);

		$result = $this->assertQuery(
			"DELETE a, b FROM wptests_dummy a, wptests_dummy b
				WHERE a.option_name LIKE '\_transient\_%'
				AND a.option_name NOT LIKE '\_transient\_timeout_%'
				AND b.option_name = CONCAT( '_transient_timeout_', SUBSTRING( a.option_name, 12 ) );"
		);
		$this->assertEquals(
			2,
			$result
		);
	}

	/**
	 * @dataProvider multiTableDeletesWithUnmatchedRows
	 */
	public function testMultiTableDeleteSkipsUnmatchedRows( string $delete ): void {
		if ( false !== strpos( $delete, 'RIGHT JOIN' ) && version_compare( $this->engine->get_sqlite_version(), '3.39.0', '<' ) ) {
			$this->markTestSkipped( 'SQLite versions before 3.39.0 do not support RIGHT JOIN.' );
		}

		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY, type TEXT)' );
		$this->assertQuery( 'CREATE TABLE pm (id INT PRIMARY KEY, post_id INT)' );
		$this->assertQuery( "INSERT INTO p VALUES (1, 'revision'), (2, 'revision'), (3, 'post')" );
		$this->assertQuery( 'INSERT INTO pm VALUES (1, 1), (2, 1), (3, 3)' );

		// Post 1 matches metadata with ROWID 0. Post 2 has no matching metadata.
		$this->sqlite->exec( 'UPDATE pm SET rowid = 0 WHERE id = 1' );
		$this->assertSame( 4, $this->assertQuery( $delete ) );

		$result = $this->assertQuery( 'SELECT id FROM p ORDER BY id' );
		$this->assertSame( array( '3' ), array_column( $result, 'id' ) );
		$result = $this->assertQuery( 'SELECT id FROM pm ORDER BY id' );
		$this->assertSame( array( '3' ), array_column( $result, 'id' ) );
	}

	public static function multiTableDeletesWithUnmatchedRows(): array {
		return array(
			'LEFT JOIN'  => array( "DELETE p, pm FROM p LEFT JOIN pm ON pm.post_id = p.id WHERE p.type = 'revision'" ),
			'USING'      => array( "DELETE FROM p, pm USING p LEFT JOIN pm ON pm.post_id = p.id WHERE p.type = 'revision'" ),
			'RIGHT JOIN' => array( "DELETE pm, p FROM pm RIGHT JOIN p ON pm.post_id = p.id WHERE p.type = 'revision'" ),
		);
	}

	public function testMultiTableDeleteWithLeftJoinAndNoMatchesInJoinedTable(): void {
		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE pm (id INT PRIMARY KEY, post_id INT)' );
		$this->assertQuery( 'INSERT INTO p VALUES (1), (2), (3)' );
		$this->assertQuery( 'INSERT INTO pm VALUES (1, 3)' );

		// Only the joined table is a target, and it has no matching rows.
		$result = $this->assertQuery( 'DELETE pm FROM p LEFT JOIN pm ON pm.post_id = p.id WHERE p.id < 3' );
		$this->assertSame( 0, $result );

		// Both tables are targets, and the joined table has no matching rows.
		$result = $this->assertQuery( 'DELETE p, pm FROM p LEFT JOIN pm ON pm.post_id = p.id WHERE p.id < 3' );
		$this->assertSame( 2, $result );

		$result = $this->assertQuery( 'SELECT id FROM p ORDER BY id' );
		$this->assertSame( array( '3' ), array_column( $result, 'id' ) );
		$result = $this->assertQuery( 'SELECT id FROM pm ORDER BY id' );
		$this->assertSame( array( '1' ), array_column( $result, 'id' ) );
	}

	public function testMultiTableDeleteWithNoMatchesInMiddleTable(): void {
		$this->assertQuery( 'CREATE TABLE a (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE b (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE c (id INT PRIMARY KEY)' );
		$this->assertQuery( 'INSERT INTO a VALUES (1), (2), (3)' );
		$this->assertQuery( 'INSERT INTO b VALUES (3)' );
		$this->assertQuery( 'INSERT INTO c VALUES (1), (2), (3)' );

		$result = $this->assertQuery(
			'DELETE a, b, c FROM a LEFT JOIN b ON b.id = a.id LEFT JOIN c ON c.id = a.id WHERE a.id < 3'
		);
		$this->assertSame( 4, $result );

		foreach ( array( 'a', 'b', 'c' ) as $table ) {
			$result = $this->assertQuery( "SELECT id FROM $table ORDER BY id" );
			$this->assertSame( array( '3' ), array_column( $result, 'id' ), $table );
		}
	}

	public function testDeleteReturnsZeroAffectedRowsWhenNoMatchingRows() {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );

		$result = $this->assertQuery( 'DELETE FROM t WHERE id = 1' );
		$this->assertSame( 1, $result );
		$this->assertSame( 1, $this->last_result );

		$result = $this->assertQuery( 'DELETE FROM t WHERE id = 1' );
		$this->assertSame( 0, $result );
		$this->assertSame( 0, $this->last_result );
	}

	public function testUpdateReturnsZeroAffectedRowsWhenNoMatchingRows() {
		$this->assertQuery( 'CREATE TABLE t (id INT, val TEXT)' );
		$this->assertQuery( "INSERT INTO t (id, val) VALUES (1, 'a')" );

		$result = $this->assertQuery( "UPDATE t SET val = 'b' WHERE id = 1" );
		$this->assertSame( 1, $result );

		$result = $this->assertQuery( "UPDATE t SET val = 'c' WHERE id = 999" );
		$this->assertSame( 0, $result );
		$this->assertSame( 0, $this->last_result );
	}

	public function testTranslatesDoubleAlterTable() {
		$result = $this->assertQuery(
			'ALTER TABLE _options
				ADD INDEX test_index(option_name(140),option_value(51)),
				DROP INDEX test_index,
				ADD INDEX test_index2(option_name(140),option_value(51))
			'
		);
		$this->assertSame( 0, $result );

		$result = $this->assertQuery(
			'SHOW INDEX FROM _options'
		);
		$this->assertCount( 3, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );
		$this->assertEquals( 'test_index2', $result[1]->Key_name );
		$this->assertEquals( 'test_index2', $result[2]->Key_name );
	}

	public function testTranslatesComplexSelect() {
		$this->assertQuery(
			"CREATE TABLE wptests_postmeta (
				meta_id bigint(20) unsigned NOT NULL auto_increment,
				post_id bigint(20) unsigned NOT NULL default '0',
				meta_key varchar(255) default NULL,
				meta_value longtext,
				PRIMARY KEY  (meta_id),
				KEY post_id (post_id),
				KEY meta_key (meta_key(191))
			) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
		);
		$this->assertQuery(
			"CREATE TABLE wptests_posts (
				ID bigint(20) unsigned NOT NULL auto_increment,
				post_status varchar(20) NOT NULL default 'open',
				post_type varchar(20) NOT NULL default 'post',
				post_date varchar(20) NOT NULL default 'post',
				PRIMARY KEY  (ID)
			) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
		);
		$result = $this->assertQuery(
			"SELECT SQL_CALC_FOUND_ROWS  wptests_posts.ID
				FROM wptests_posts  INNER JOIN wptests_postmeta ON ( wptests_posts.ID = wptests_postmeta.post_id )
				WHERE 1=1
				AND (
					NOT EXISTS (
						SELECT 1 FROM wptests_postmeta mt1
						WHERE mt1.post_ID = wptests_postmeta.post_ID
						LIMIT 1
					)
				)
				 AND (
					(wptests_posts.post_type = 'post' AND (wptests_posts.post_status = 'publish'))
				)
			GROUP BY wptests_posts.ID
			ORDER BY wptests_posts.post_date DESC
			LIMIT 0, 10"
		);

		// No exception is good enough of a test for now
		$this->assertTrue( true );
	}

	public function testTranslatesUtf8Insert() {
		$this->assertQuery(
			"INSERT INTO _options VALUES(1,'ąłółźćę†','ąłółźćę†')"
		);
		$this->assertCount(
			1,
			$this->assertQuery( 'SELECT * FROM _options' )
		);
		$this->assertQuery( 'DELETE FROM _options' );
	}

	public function testRandUnseededReturnsFloatInRange() {
		for ( $i = 0; $i < 100; $i++ ) {
			$this->assertQuery( 'SELECT RAND() AS r' );
			$results = $this->last_result;
			$value   = (float) $results[0]->r;
			$this->assertGreaterThanOrEqual( 0.0, $value );
			$this->assertLessThan( 1.0, $value );
		}
	}

	public function testRandSeededProducesDeterministicValues() {
		// MySQL reference values for RAND(0), RAND(1), RAND(5).
		$seeds_and_expected = array(
			0 => 0.15522042769494,
			1 => 0.40540353712198,
			5 => 0.40613597483014,
		);
		foreach ( $seeds_and_expected as $seed => $expected ) {
			$this->assertQuery( "SELECT RAND($seed) AS r" );
			$results = $this->last_result;
			$value   = (float) $results[0]->r;
			$this->assertEqualsWithDelta( $expected, $value, 1e-12, "RAND($seed) mismatch" );
		}
	}

	public function testRandSeededStateIsResetBetweenStatements() {
		// Each statement must restart the sequence from its own seed, even when
		// an intervening statement used a different seed. This pins down the
		// per-statement flush contract.
		$this->assertQuery( 'SELECT RAND(3) AS r' );
		$first_of_3 = (float) $this->last_result[0]->r;

		$this->assertQuery( 'SELECT RAND(5) AS r' );
		$first_of_5 = (float) $this->last_result[0]->r;

		$this->assertQuery( 'SELECT RAND(3) AS r' );
		$first_of_3_again = (float) $this->last_result[0]->r;

		$this->assertSame( $first_of_3, $first_of_3_again );
		$this->assertNotSame( $first_of_3, $first_of_5 );
	}

	public function testRandSeededAndUnseededInSameQueryAreIndependent() {
		// In MySQL, unseeded RAND() uses the thread-level random state and is
		// independent of RAND(N) seeding. Running the same combined query
		// twice must reproduce the seeded column exactly, and the unseeded
		// columns must vary between runs (probability of collision is ~2^-53
		// per pair, so a match would indicate a shared state bug, not luck).
		$this->assertQuery( 'SELECT RAND(1) AS r1, RAND() AS r2, RAND() AS r3' );
		$run1 = $this->last_result[0];

		$this->assertQuery( 'SELECT RAND(1) AS r1, RAND() AS r2, RAND() AS r3' );
		$run2 = $this->last_result[0];

		// Seeded column is stable across runs.
		$this->assertSame( (float) $run1->r1, (float) $run2->r1 );
		$this->assertEqualsWithDelta( 0.40540353712198, (float) $run1->r1, 1e-12 );

		// Unseeded columns vary.
		$this->assertTrue(
			(float) $run1->r2 !== (float) $run2->r2
			|| (float) $run1->r3 !== (float) $run2->r3,
			'Unseeded RAND() must vary between identical queries.'
		);

		// All unseeded values are in [0, 1).
		foreach ( array( $run1->r2, $run1->r3, $run2->r2, $run2->r3 ) as $value ) {
			$this->assertGreaterThanOrEqual( 0.0, (float) $value );
			$this->assertLessThan( 1.0, (float) $value );
		}
	}

	public function testRandMultiRowReturnsDifferentValues() {
		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('a', '1'), ('b', '2'), ('c', '3')" );
		$this->assertQuery( 'SELECT RAND() AS r FROM _options' );
		$results = $this->last_result;
		$values  = array_map(
			function ( $row ) {
				return $row->r;
			},
			$results
		);

		// At least two distinct values among three rows.
		$this->assertGreaterThan( 1, count( array_unique( $values ) ) );
	}

	public function testRandSeededMultiRowProducesDeterministicSequence() {
		// Per the MySQL docs: with a constant seed, RAND(N) is initialized
		// once per statement and advances on each row. Values below are
		// from the MySQL 8.4 manual example "SELECT i, RAND(3) FROM t".
		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('a', '1'), ('b', '2'), ('c', '3')" );
		$this->assertQuery( 'SELECT RAND(3) AS r FROM _options' );
		$results = $this->last_result;
		$this->assertCount( 3, $results );
		$this->assertEqualsWithDelta( 0.90576975597606, (float) $results[0]->r, 1e-12 );
		$this->assertEqualsWithDelta( 0.37307905813035, (float) $results[1]->r, 1e-12 );
		$this->assertEqualsWithDelta( 0.14808605345719, (float) $results[2]->r, 1e-12 );

		// A second identical query must restart the sequence from seed 3,
		// not continue where the previous statement left off.
		$this->assertQuery( 'SELECT RAND(3) AS r FROM _options' );
		$results = $this->last_result;
		$this->assertEqualsWithDelta( 0.90576975597606, (float) $results[0]->r, 1e-12 );
		$this->assertEqualsWithDelta( 0.37307905813035, (float) $results[1]->r, 1e-12 );
		$this->assertEqualsWithDelta( 0.14808605345719, (float) $results[2]->r, 1e-12 );
	}

	public function testRandNonConstantSeedReinitializesPerRow() {
		// Per the MySQL docs: with a non-constant seed (e.g. a column), the
		// LCG is reinitialized for each row, so every row gets the first
		// value of the sequence for its own seed. We verify this indirectly
		// by comparing against RAND(seed) called from scalar subqueries.
		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('a', '1'), ('b', '2'), ('c', '3')" );

		$this->assertQuery( 'SELECT RAND(CAST(option_value AS SIGNED)) AS r FROM _options ORDER BY option_name' );
		$per_row = $this->last_result;

		$this->assertQuery( 'SELECT RAND(1) AS r' );
		$r1 = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(2) AS r' );
		$r2 = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(3) AS r' );
		$r3 = (float) $this->last_result[0]->r;

		$this->assertEqualsWithDelta( $r1, (float) $per_row[0]->r, 1e-12 );
		$this->assertEqualsWithDelta( $r2, (float) $per_row[1]->r, 1e-12 );
		$this->assertEqualsWithDelta( $r3, (float) $per_row[2]->r, 1e-12 );
	}

	public function testRandOrderBy() {
		$this->assertQuery(
			'INSERT INTO _options (option_name, option_value) VALUES '
			. "('a', '1'), ('b', '2'), ('c', '3'), ('d', '4'), ('e', '5')"
		);

		// Unseeded `ORDER BY RAND() LIMIT N` — the common "random sample" pattern.
		$this->assertQuery( 'SELECT option_name FROM _options ORDER BY RAND() LIMIT 2' );
		$rows = $this->last_result;
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertContains( $row->option_name, array( 'a', 'b', 'c', 'd', 'e' ) );
		}

		// Seeded `ORDER BY RAND(N)` is a deterministic permutation: running the
		// same query twice yields the same order, and every row appears once.
		$extract = function ( $results ) {
			return array_map(
				function ( $row ) {
					return $row->option_name;
				},
				$results
			);
		};
		$this->assertQuery( 'SELECT option_name FROM _options ORDER BY RAND(1)' );
		$first = $extract( $this->last_result );
		$this->assertQuery( 'SELECT option_name FROM _options ORDER BY RAND(1)' );
		$second = $extract( $this->last_result );
		$this->assertSame( $first, $second );
		$sorted = $first;
		sort( $sorted );
		$this->assertSame( array( 'a', 'b', 'c', 'd', 'e' ), $sorted );
	}

	public function testRandNullIsEquivalentToZeroSeed() {
		// In MySQL, RAND(NULL) is equivalent to RAND(0) because val_int()
		// on a NULL argument returns 0. Verified against MySQL 9.6.
		$this->assertQuery( 'SELECT RAND(NULL) AS r' );
		$this->assertEqualsWithDelta(
			0.15522042769493574,
			(float) $this->last_result[0]->r,
			1e-12
		);

		// The same rule applies when the seed expression evaluates to NULL
		// at runtime rather than being a literal NULL.
		$this->assertQuery( 'SELECT RAND(NULLIF(1, 1)) AS r' );
		$this->assertEqualsWithDelta(
			0.15522042769493574,
			(float) $this->last_result[0]->r,
			1e-12
		);
	}

	public function testRandFloatSeedRoundsToNearestInteger() {
		// MySQL's val_int() on DOUBLE rounds to nearest, so RAND(3.9) is
		// equivalent to RAND(4) and RAND(3.1) to RAND(3).
		$this->assertQuery( 'SELECT RAND(3.9) AS r' );
		$from_float = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(4) AS r' );
		$from_int = (float) $this->last_result[0]->r;
		$this->assertSame( $from_int, $from_float );

		$this->assertQuery( 'SELECT RAND(3.1) AS r' );
		$from_float = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(3) AS r' );
		$from_int = (float) $this->last_result[0]->r;
		$this->assertSame( $from_int, $from_float );
	}

	public function testRandStringSeedIsCoercedLikeMySQL() {
		// Numeric strings are coerced through float-then-round; non-numeric
		// strings fall back to 0, matching MySQL's val_int() semantics.
		$this->assertQuery( "SELECT RAND('5') AS r" );
		$from_string = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(5) AS r' );
		$from_int = (float) $this->last_result[0]->r;
		$this->assertSame( $from_int, $from_string );

		$this->assertQuery( "SELECT RAND('3.9') AS r" );
		$from_string = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(4) AS r' );
		$from_int = (float) $this->last_result[0]->r;
		$this->assertSame( $from_int, $from_string );

		$this->assertQuery( "SELECT RAND('abc') AS r" );
		$from_bad_string = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(0) AS r' );
		$from_zero = (float) $this->last_result[0]->r;
		$this->assertSame( $from_zero, $from_bad_string );
	}

	public function testRandNegativeSeedIsDeterministicAndInRange() {
		// Negative seeds fold into uint32 (matching MySQL's cast-to-uint32
		// before the LCG init). The exact value is defined by the LCG; this
		// test pins determinism and range, not a reference constant.
		$this->assertQuery( 'SELECT RAND(-1) AS r' );
		$v1 = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(-1) AS r' );
		$v2 = (float) $this->last_result[0]->r;
		$this->assertSame( $v1, $v2 );
		$this->assertGreaterThanOrEqual( 0.0, $v1 );
		$this->assertLessThan( 1.0, $v1 );
	}

	public function testRandMultipleCallSitesShareLcgState() {
		// Documented divergence from MySQL: each Item_func_rand in MySQL
		// owns its own LCG state, so `SELECT RAND(1), RAND(1)` returns
		// (v, v). This UDF keeps a single per-connection state, so the
		// second call advances the shared stream and returns the next
		// value. Pin the current behavior so any future change is explicit.
		$this->assertQuery( 'SELECT RAND(1) AS a, RAND(1) AS b' );
		$row = $this->last_result[0];
		$this->assertEqualsWithDelta( 0.40540353712198, (float) $row->a, 1e-12 );
		$this->assertNotEquals( (float) $row->a, (float) $row->b );
		$this->assertGreaterThanOrEqual( 0.0, (float) $row->b );
		$this->assertLessThan( 1.0, (float) $row->b );
	}

	public function testRandSeededResetsAcrossStatementsInsideTransaction() {
		// The per-statement flush contract must hold inside a transaction.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SELECT RAND(1) AS r' );
		$a = (float) $this->last_result[0]->r;
		$this->assertQuery( 'SELECT RAND(1) AS r' );
		$b = (float) $this->last_result[0]->r;
		$this->assertQuery( 'COMMIT' );
		$this->assertSame( $a, $b );
		$this->assertEqualsWithDelta( 0.40540353712198, $a, 1e-12 );
	}

	public function testRandInWhereClauseRuns() {
		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('a', '1'), ('b', '2'), ('c', '3')" );
		// Sanity: a predicate that is always true / always false.
		$this->assertQuery( 'SELECT COUNT(*) AS c FROM _options WHERE RAND() < 2' );
		$this->assertSame( 3, (int) $this->last_result[0]->c );
		$this->assertQuery( 'SELECT COUNT(*) AS c FROM _options WHERE RAND() > 2' );
		$this->assertSame( 0, (int) $this->last_result[0]->c );
	}

	public function testRandInUpdateAndInsert() {
		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('a', '0')" );
		$this->assertQuery( "UPDATE _options SET option_value = RAND(1) WHERE option_name = 'a'" );
		$this->assertQuery( "SELECT option_value FROM _options WHERE option_name = 'a'" );
		$this->assertEqualsWithDelta(
			0.40540353712198,
			(float) $this->last_result[0]->option_value,
			1e-12
		);

		$this->assertQuery( "INSERT INTO _options (option_name, option_value) VALUES ('b', RAND(1))" );
		$this->assertQuery( "SELECT option_value FROM _options WHERE option_name = 'b'" );
		$this->assertEqualsWithDelta(
			0.40540353712198,
			(float) $this->last_result[0]->option_value,
			1e-12
		);
	}

	public function testTranslatesUtf8SELECT() {
		$this->assertQuery(
			"INSERT INTO _options VALUES(1,'ąłółźćę†','ąłółźćę†')"
		);
		$this->assertCount(
			1,
			$this->assertQuery( 'SELECT * FROM _options' )
		);

		$this->assertQuery(
			"SELECT option_name as 'ą' FROM _options WHERE option_name='ąłółźćę†' AND option_value='ąłółźćę†'"
		);

		$this->assertEquals(
			array( (object) array( 'ą' => 'ąłółźćę†' ) ),
			$this->last_result
		);

		$this->assertQuery(
			"SELECT option_name as 'ą' FROM _options WHERE option_name LIKE '%ółźć%'"
		);

		$this->assertEquals(
			array( (object) array( 'ą' => 'ąłółźćę†' ) ),
			$this->last_result
		);

		$this->assertQuery( 'DELETE FROM _options' );
	}

	public function testTranslateLikeBinary() {
		// Create a temporary table for testing
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
              ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
              name varchar(20)
       	    )'
		);

		// Insert data into the table
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('first');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('FIRST');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('second');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('%special%');" );
		$this->assertQuery( 'INSERT INTO _tmp_table (name) VALUES (NULL);' );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('special%chars');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('special_chars');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('special\\\\chars');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('aste*risk');" );
		$this->assertQuery( "INSERT INTO _tmp_table (name) VALUES ('question?mark');" );

		// Test exact string
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'first'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'first', $result[0]->name );

		// Test exact string with no matches
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'third'" );
		$this->assertCount( 0, $result );

		// Test mixed case
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'First'" );
		$this->assertCount( 0, $result );

		// Test % wildcard
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'f%'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'first', $result[0]->name );

		// Test % wildcard with no matches
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'x%'" );
		$this->assertCount( 0, $result );

		// Test "%" character (not a wildcard)
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'special\\%chars'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'special%chars', $result[0]->name );

		// Test _ wildcard
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'f_rst'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'first', $result[0]->name );

		// Test _ wildcard with no matches
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'x_yz'" );
		$this->assertCount( 0, $result );

		// Test "_" character (not a wildcard)
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'special\\_chars'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'special_chars', $result[0]->name );

		// Test escaping of "*"
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'aste*risk'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'aste*risk', $result[0]->name );

		// Test escaping of "*" with no matches
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'f*'" );
		$this->assertCount( 0, $result );

		// Test escaping of "?"
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'question?mark'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'question?mark', $result[0]->name );

		// Test escaping of "?" with no matches
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'f?rst'" );
		$this->assertCount( 0, $result );

		// Test escaping of character class
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY '[f]irst'" );
		$this->assertCount( 0, $result );

		// Test NULL
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE name LIKE BINARY NULL' );
		$this->assertCount( 0, $result );

		// Test pattern with special characters using LIKE BINARY
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY '%special%'" );
		$this->assertCount( 4, $result );
		$this->assertEquals( '%special%', $result[0]->name );
		$this->assertEquals( 'special%chars', $result[1]->name );
		$this->assertEquals( 'special_chars', $result[2]->name );
		$this->assertEquals( 'special\chars', $result[3]->name );

		// Test escaping - "\t" is a tab character
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'firs\\t'" );
		$this->assertCount( 0, $result );

		// Test escaping - "\\t" is "t" (input resolves to "\t", which LIKE resolves to "t")
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'firs\\\\t'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'first', $result[0]->name );

		// Test escaping - "\%" is a "%" literal
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'special\\%chars'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'special%chars', $result[0]->name );

		// Test escaping - "\\%" is also a "%" literal
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'special\\\\%chars'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'special%chars', $result[0]->name );

		// Test escaping - "\\\%" is "\" and a wildcard
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE BINARY 'special\\\\\\%chars'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'special\\chars', $result[0]->name );

		// Test LIKE without BINARY
		$result = $this->assertQuery( "SELECT * FROM _tmp_table WHERE name LIKE 'FIRST'" );
		$this->assertCount( 2, $result ); // Should match both 'first' and 'FIRST'
	}

	/**
	 * @dataProvider dataLikePatterns
	 */
	public function testLikePatternPreservesBytes( $pattern, $expected ): void {
		$functions = new WP_SQLite_PDO_User_Defined_Functions();

		$this->assertSame( $expected, $functions->_helper_like_to_glob_pattern( $pattern ) );
	}

	public function dataLikePatterns(): array {
		return array(
			'null'                 => array( null, null ),
			'empty'                => array( '', '' ),
			'raw bytes'            => array( "\xff\xfe\x80", "\xff\xfe\x80" ),
			'escaped byte'         => array( "\\\xff", "\xff" ),
			'truncated UTF-8'      => array( "\xe2\x82", "\xe2\x82" ),
			'overlong UTF-8'       => array( "\xc0\xaf", "\xc0\xaf" ),
			'surrogate'            => array( "\xed\xa0\x80", "\xed\xa0\x80" ),
			'escaped newline'      => array( "\\\n", "\n" ),
			'escaped CRLF'         => array( "\\\r\\\n", "\r\n" ),
			'escaped null byte'    => array( "\\\0", "\0" ),
			'escaped Unicode'      => array( '\\©\\🙂', '©🙂' ),
			'wildcards with bytes' => array( "\xff%_\xfe", "\xff*?\xfe" ),
			'escaped wildcards'    => array( "\xff\\%\\_", "\xff%_" ),
			'escaped backslash'    => array( "\xff\\\\", "\xff\\" ),
			'GLOB metacharacters'  => array( "\xff*?[]", "\xff[*][?][[][]]" ),
			'leading escaped \\'   => array( '\\\\%\\\\_', '\\*\\?' ),
			'escaped \\ and %'     => array( '\\\\\\%', '\\%' ),
			'adjacent wildcards'   => array( '%%__', '**??' ),
			'escaped GLOB chars'   => array( '\\*\\?\\[\\]', '[*][?][[][]]' ),
			'trailing backslash'   => array( 'a\\', 'a\\' ),
		);
	}

	public function testLikePatternConvertsLongPatterns(): void {
		$functions = new WP_SQLite_PDO_User_Defined_Functions();
		$pattern   = str_repeat( '\\\\', 1000 ) . str_repeat( 'a', 1000 ) . '%';
		$expected  = str_repeat( '\\', 1000 ) . str_repeat( 'a', 1000 ) . '*';

		// A low backtracking limit makes a backtracking regex conversion fail.
		$backtrack_limit = ini_set( 'pcre.backtrack_limit', '1000' );
		try {
			$this->assertSame( $expected, $functions->_helper_like_to_glob_pattern( $pattern ) );
		} finally {
			ini_set( 'pcre.backtrack_limit', $backtrack_limit );
		}
	}

	public function testLikeBinaryWithNumericPatterns(): void {
		$this->assertSame( '1', $this->engine->query( "SELECT '123' LIKE BINARY 123" )->fetchColumn() );
		$this->assertSame( '1', $this->engine->query( "SELECT '12.5' LIKE BINARY 12.5" )->fetchColumn() );
	}

	/**
	 * @dataProvider dataLikeBinaryPatterns
	 */
	public function testLikeBinaryPreservesPatternBytes( $value, $pattern, $expected ): void {
		$query = sprintf(
			'SELECT %s LIKE BINARY %s',
			null === $value ? 'NULL' : $this->engine->quote( $value ),
			null === $pattern ? 'NULL' : $this->engine->quote( $pattern )
		);

		$this->assertSame( $expected, $this->engine->query( $query )->fetchColumn() );
	}

	public function dataLikeBinaryPatterns(): array {
		return array(
			'raw byte'          => array( "\xff", "\xff", '1' ),
			'escaped byte'      => array( "\xff", "\\\xff", '1' ),
			'nonmatching text'  => array( "\xffa", "\xffb", '0' ),
			'percent wildcard'  => array( "\xfftail", "\xff%", '1' ),
			'underscore'        => array( "\xffx", "\xff_", '1' ),
			'escaped wildcards' => array( "\xff%_", "\xff\\%\\_", '1' ),
			'escaped newline'   => array( "\n", "\\\n", '1' ),
			'escaped Unicode'   => array( '©🙂', '\\©\\🙂', '1' ),
			'literal brackets'  => array( 'a[b]', 'a[b]', '1' ),
			'bracket class ab]' => array( 'ab]', 'a[b]', '0' ),
			'bracket class a[]' => array( 'a[]', 'a[b]', '0' ),
			'unmatched bracket' => array( 'a[bc', 'a[bc', '1' ),
			'escaped bracket'   => array( 'a[b]', 'a\\[b]', '1' ),
			'bracket and %'     => array( 'a[xyz]', 'a[%]', '1' ),
			'bracket and _'     => array( 'a[x]', 'a[_]', '1' ),
			'bracket _ miss'    => array( 'ax', 'a[_]', '0' ),
			'2 \ and %'         => array( '\\tail', '\\\\%', '1' ),
			'2 \ and % miss'    => array( '%', '\\\\%', '0' ),
			'1 \ and %'         => array( '%', '\\%', '1' ),
			'1 \ and % miss'    => array( 'x', '\\%', '0' ),
			'3 \ and %'         => array( '\\%', '\\\\\\%', '1' ),
			'3 \ and % miss'    => array( '\\x', '\\\\\\%', '0' ),
			'4 \ and %'         => array( '\\\\x', '\\\\\\\\%', '1' ),
			'a, 2 \ and %'      => array( 'a\\tail', 'a\\\\%', '1' ),
			'a, 1 \ and % miss' => array( 'ax', 'a\\%', '0' ),
			'2 \ and _'         => array( '\\x', '\\\\_', '1' ),
			'1 \ and _ miss'    => array( 'x', '\\_', '0' ),
			'3 \ and _'         => array( '\\_', '\\\\\\_', '1' ),
			'3 \ and _ miss'    => array( '\\x', '\\\\\\_', '0' ),
			'a, 2 \ and _'      => array( 'a\\x', 'a\\\\_', '1' ),
			'a, 1 \ and _ miss' => array( 'ax', 'a\\_', '0' ),
			'adjacent %'        => array( 'ab', '%%', '1' ),
			'adjacent _'        => array( 'ab', '__', '1' ),
			'adjacent _ miss'   => array( 'abc', '__', '0' ),
			'2 \ and adjacent'  => array( '\\ab', '\\\\__', '1' ),
			'long escaped run'  => array(
				'a' . str_repeat( '\\', 1000 ) . 'tail',
				'a' . str_repeat( '\\\\', 1000 ) . '%%',
				'1',
			),
			'null pattern'      => array( 'x', null, null ),
			'null value'        => array( null, 'x', null ),
		);
	}

	/**
	 * @dataProvider stringifyFetchesProvider
	 */
	public function testStringifyFetchesDoesNotAffectUniqueKeys( bool $stringify_fetches ): void {
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, $stringify_fetches );

		$this->assertQuery( 'CREATE TABLE t (id INT, email VARCHAR(50), UNIQUE KEY ue (email))' );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'UNIQUE KEY `ue` (`email`)', $result[0]->{'Create Table'} );

		// The unique key is kept when ALTER TABLE recreates the table.
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN name TEXT' );
		$this->assertQuery( "INSERT INTO t (id, email) VALUES (1, 'a@example.com')" );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'UNIQUE constraint failed: t.email' );
		$this->assertQuery( "INSERT INTO t (id, email) VALUES (2, 'a@example.com')" );
	}

	public function testUniqueConstraints() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT NOT NULL,
				name varchar(20) NOT NULL default 'default-value',
				unique_name varchar(20) NOT NULL default 'unique-default-value',
				inline_unique_name varchar(30) NOT NULL default 'inline-unique-default-value' UNIQUE,
				UNIQUE KEY unique_name (unique_name),
				UNIQUE KEY compound_name (name, unique_name)
			);"
		);

		// Insert a row with default values.
		$this->assertQuery( 'INSERT INTO _tmp_table (ID) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE ID = 1' );
		$this->assertEquals(
			array(
				(object) array(
					'ID'                 => '1',
					'name'               => 'default-value',
					'unique_name'        => 'unique-default-value',
					'inline_unique_name' => 'inline-unique-default-value',
				),
			),
			$result
		);

		// Insert another row.
		$this->assertQuery(
			"INSERT INTO _tmp_table VALUES (2, 'ANOTHER-VALUE', 'ANOTHER-UNIQUE-VALUE', 'ANOTHER-INLINE-UNIQUE-VALUE')"
		);

		// This should fail because of the UNIQUE constraints.
		$error = '';
		try {
			$this->assertQuery(
				"UPDATE _tmp_table SET unique_name = 'unique-default-value' WHERE ID = 2"
			);
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.unique_name', $error );

		$error = '';
		try {
			$this->assertQuery(
				"UPDATE _tmp_table SET inline_unique_name = 'inline-unique-default-value' WHERE ID = 2"
			);
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.inline_unique_name', $error );

		// Updating "name" to the same value as the first row should pass.
		$this->assertQuery(
			"UPDATE _tmp_table SET name = 'default-value' WHERE ID = 2"
		);
		$this->assertEquals(
			array(
				(object) array(
					'ID'                 => '2',
					'name'               => 'default-value',
					'unique_name'        => 'ANOTHER-UNIQUE-VALUE',
					'inline_unique_name' => 'ANOTHER-INLINE-UNIQUE-VALUE',
				),
			),
			$this->assertQuery( 'SELECT * FROM _tmp_table WHERE ID = 2' )
		);

		// Updating also "unique_name" should fail on the compound UNIQUE key.
		$error = '';
		try {
			$this->assertQuery(
				"UPDATE _tmp_table SET inline_unique_name = 'inline-unique-default-value' WHERE ID = 2"
			);
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'UNIQUE constraint failed: _tmp_table.inline_unique_name', $error );

		$result = $this->assertQuery( 'SELECT * FROM _tmp_table WHERE ID = 2' );
		$this->assertEquals(
			array(
				(object) array(
					'ID'                 => '2',
					'name'               => 'default-value',
					'unique_name'        => 'ANOTHER-UNIQUE-VALUE',
					'inline_unique_name' => 'ANOTHER-INLINE-UNIQUE-VALUE',
				),
			),
			$result
		);
	}

	public function testDefaultNullValue() {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				name varchar(20) default NULL,
				no_default varchar(20) NOT NULL
			);'
		);

		$result = $this->assertQuery(
			'DESCRIBE _tmp_table;'
		);
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(20)',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'no_default',
					'Type'    => 'varchar(20)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$result
		);
	}

	public function testCurrentTimestamp() {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// SELECT
		$results = $this->assertQuery(
			'SELECT
				current_timestamp AS t1,
				CURRENT_TIMESTAMP AS t2,
				current_timestamp() AS t3,
				CURRENT_TIMESTAMP() AS t4'
		);
		$this->assertIsArray( $results );
		$this->assertCount( 1, $results );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $results[0]->t1 );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $results[0]->t2 );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $results[0]->t3 );

		// INSERT
		$this->assertQuery(
			"INSERT INTO _dates (option_name, option_value) VALUES ('first', CURRENT_TIMESTAMP())"
		);
		$results = $this->assertQuery( 'SELECT option_value AS t FROM _dates' );
		$this->assertCount( 1, $results );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $results[0]->t );

		// UPDATE
		$this->assertQuery( "UPDATE _dates SET option_value = '0000-00-00 00:00:00'" );
		$results = $this->assertQuery( 'SELECT option_value AS t FROM _dates' );
		$this->assertCount( 1, $results );
		$this->assertEquals( '0000-00-00 00:00:00', $results[0]->t );

		$this->assertQuery( 'UPDATE _dates SET option_value = CURRENT_TIMESTAMP()' );
		$results = $this->assertQuery( 'SELECT option_value AS t FROM _dates' );
		$this->assertCount( 1, $results );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $results[0]->t );
		$this->assertNotEquals( '0000-00-00 00:00:00', $results[0]->t );

		// DELETE
		// We can only assert that the query passes. It is not guaranteed that we'll actually
		// delete the existing record, as the delete query could fall into a different second.
		$this->assertQuery( 'DELETE FROM _dates WHERE option_value = CURRENT_TIMESTAMP()' );
	}

	public function testDatabaseFunction(): void {
		$this->assertQuery( "SELECT DATABASE(), CONCAT('test-', (SELECT DATABASE()))" );
		$this->assertEquals(
			array(
				(object) array(
					'DATABASE()'                           => 'wp',
					"CONCAT('test-', (SELECT DATABASE()))" => 'test-wp',
				),
			),
			$this->last_result
		);
	}

	public function testGroupByHaving() {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				name varchar(20)
			);'
		);

		$this->assertQuery(
			"INSERT INTO _tmp_table VALUES ('a'), ('b'), ('b'), ('c'), ('c'), ('c')"
		);

		$result = $this->assertQuery(
			'SELECT name, COUNT(*) as count FROM _tmp_table GROUP BY name HAVING COUNT(*) > 1'
		);
		$this->assertEquals(
			array(
				(object) array(
					'name'  => 'b',
					'count' => '2',
				),
				(object) array(
					'name'  => 'c',
					'count' => '3',
				),
			),
			$result
		);
	}

	public function testHavingWithoutGroupBy() {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				name varchar(20)
			);'
		);

		$this->assertQuery(
			"INSERT INTO _tmp_table VALUES ('a'), ('b'), ('b'), ('c'), ('c'), ('c')"
		);

		// HAVING condition satisfied
		$result = $this->assertQuery(
			"SELECT 'T' FROM _tmp_table HAVING COUNT(*) > 1"
		);
		$this->assertEquals(
			array(
				(object) array(
					'T' => 'T',
				),
			),
			$result
		);

		// HAVING condition not satisfied
		$result = $this->assertQuery(
			"SELECT 'T' FROM _tmp_table HAVING COUNT(*) > 100"
		);
		$this->assertEquals(
			array(),
			$result
		);

		// DISTINCT ... HAVING, where only some results meet the HAVING condition
		$result = $this->assertQuery(
			'SELECT DISTINCT name FROM _tmp_table HAVING COUNT(*) > 1'
		);
		$this->assertEquals(
			array(
				(object) array(
					'name' => 'b',
				),
				(object) array(
					'name' => 'c',
				),
			),
			$result
		);
	}

	/**
	 * @dataProvider mysqlVariablesToTest
	 */
	public function testSelectVariable( $variable_name ) {
		// Make sure the query does not error
		$this->assertQuery( "SELECT $variable_name;" );
	}

	public static function mysqlVariablesToTest() {
		return array(
			// NOTE: This list was derived from the variables used by the UpdraftPlus plugin.
			// We will start here and plan to expand supported variables over time.
			array( '@@character_set_client' ),
			array( '@@character_set_results' ),
			array( '@@collation_connection' ),
			array( '@@GLOBAL.gtid_purged' ),
			array( '@@GLOBAL.log_bin' ),
			array( '@@GLOBAL.log_bin_trust_function_creators' ),
			array( '@@GLOBAL.sql_mode' ),
			array( '@@SESSION.max_allowed_packet' ),
			array( '@@SESSION.sql_mode' ),

			// Intentionally mix letter casing to help demonstrate case-insensitivity
			array( '@@cHarActer_Set_cLient' ),
			array( '@@gLoBAL.gTiD_purGed' ),
			array( '@@sEssIOn.sqL_moDe' ),
		);
	}

	public function testLastInsertId(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT,
				name VARCHAR(20)
			);'
		);

		$this->assertQuery( "INSERT INTO t (name) VALUES ('a')" );
		$this->assertSame( '1', $this->engine->lastInsertId() );

		$this->assertQuery( "INSERT INTO t (name) VALUES ('b')" );
		$this->assertSame( '2', $this->engine->lastInsertId() );
	}

	public function testCharLength(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				ID INTEGER PRIMARY KEY AUTO_INCREMENT,
				name VARCHAR(20)
			);'
		);

		$this->assertQuery( "INSERT INTO t (name) VALUES ('a')" );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('ab')" );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('abc')" );

		$this->assertQuery( 'SELECT CHAR_LENGTH(name) AS len FROM t' );
		$this->assertEquals(
			array(
				(object) array( 'len' => '1' ),
				(object) array( 'len' => '2' ),
				(object) array( 'len' => '3' ),
			),
			$this->last_result
		);
	}

	public function testNullCharactersInStrings(): void {
		$this->assertQuery(
			'CREATE TABLE t (id INT, name VARCHAR(20))'
		);
		$this->assertQuery(
			"INSERT INTO t (name) VALUES ('a\0b')"
		);
		$this->assertQuery(
			'SELECT name FROM t'
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => "a\0b" ),
			),
			$this->last_result
		);
	}

	public function testLargeNumberOfNullCharactersInStrings(): void {
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );

		$long_string_with_null_bytes = str_repeat( "abcdef\0xyz", 1000 );

		$this->assertQuery(
			sprintf(
				"INSERT INTO t (value) VALUES ('%s')",
				$long_string_with_null_bytes
			)
		);

		$result = $this->assertQuery( 'SELECT value FROM t' );
		$this->assertSame( $long_string_with_null_bytes, $result[0]->value );
	}

	public function testColumnDefaults(): void {
		$this->assertQuery(
			"
			CREATE TABLE t (
				name varchar(255) DEFAULT 'CURRENT_TIMESTAMP',
				type varchar(255) NOT NULL DEFAULT 'DEFAULT',
				description varchar(250) NOT NULL DEFAULT '',
				created_at timestamp DEFAULT CURRENT_TIMESTAMP,
				updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
			)
		"
		);

		$result = $this->assertQuery( 'DESCRIBE t' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'name',
					'Type'    => 'varchar(255)',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => 'CURRENT_TIMESTAMP',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'type',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'DEFAULT',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'description',
					'Type'    => 'varchar(250)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '',
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'created_at',
					'Type'    => 'timestamp',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => 'CURRENT_TIMESTAMP',
					'Extra'   => 'DEFAULT_GENERATED',
				),
				(object) array(
					'Field'   => 'updated_at',
					'Type'    => 'timestamp',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'CURRENT_TIMESTAMP',
					'Extra'   => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP',
				),
			),
			$result
		);

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			"CREATE TABLE `t` (\n"
				. "  `name` varchar(255) DEFAULT 'CURRENT_TIMESTAMP',\n"
				. "  `type` varchar(255) NOT NULL DEFAULT 'DEFAULT',\n"
				. "  `description` varchar(250) NOT NULL DEFAULT '',\n"
				. "  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,\n"
				. "  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP\n"
				. ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$result[0]->{'Create Table'}
		);
	}

	public function testSelectNonExistentColumn(): void {
		$this->assertQuery(
			'CREATE TABLE t (id INT)'
		);

		/*
		 * Here, we're basically testing that identifiers are escaped using
		 * backticks instead of double quotes. In SQLite, double quotes may
		 * fallback to a string literal and thus produce no error.
		 *
		 * See:
		 *   https://www.sqlite.org/quirks.html#double_quoted_string_literals_are_accepted
		 */
		$this->expectExceptionMessage( 'no such column: non_existent_column' );
		$this->assertQuery( 'SELECT non_existent_column FROM t LIMIT 0' );
	}

	public function testUnion(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, name VARCHAR(20))' );
		$this->assertQuery( "INSERT INTO t (id, name) VALUES (1, 'a')" );
		$this->assertQuery( "INSERT INTO t (id, name) VALUES (2, 'b')" );

		$this->assertQuery(
			'SELECT name FROM t WHERE id = 1 UNION SELECT name FROM t WHERE id = 2'
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => 'a' ),
				(object) array( 'name' => 'b' ),
			),
			$this->last_result
		);

		$this->assertQuery(
			'SELECT name FROM t WHERE id = 1 UNION SELECT name FROM t WHERE id = 1'
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => 'a' ),
			),
			$this->last_result
		);
	}

	public function testUnionAll(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, name VARCHAR(20))' );
		$this->assertQuery( "INSERT INTO t (id, name) VALUES (1, 'a')" );
		$this->assertQuery( "INSERT INTO t (id, name) VALUES (2, 'b')" );

		$this->assertQuery(
			'SELECT name FROM t WHERE id = 1 UNION SELECT name FROM t WHERE id = 2'
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => 'a' ),
				(object) array( 'name' => 'b' ),
			),
			$this->last_result
		);

		$this->assertQuery(
			'SELECT name FROM t WHERE id = 1 UNION ALL SELECT name FROM t WHERE id = 1'
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => 'a' ),
				(object) array( 'name' => 'a' ),
			),
			$this->last_result
		);
	}

	public function testInformationSchemaColumnsDatetimePrecision(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				col_date DATE,
				col_time TIME,
				col_time_fsp TIME(2),
				col_datetime DATETIME,
				col_datetime_fsp DATETIME(3),
				col_timestamp TIMESTAMP NULL,
				col_timestamp_fsp TIMESTAMP(6) NULL,
				col_generated DATETIME AS (CAST(\'2020-01-01\' AS DATETIME(6))),
				col_expression_default DATETIME DEFAULT (CAST(\'2020-01-01\' AS DATETIME(6))),
				col_year YEAR,
				col_int INT
			)'
		);

		$this->assertQuery(
			"SELECT column_name, datetime_precision FROM information_schema.columns WHERE table_name = '_tmp_table' ORDER BY ordinal_position"
		);
		$this->assertEquals(
			array(
				(object) array(
					'COLUMN_NAME'        => 'col_date',
					'DATETIME_PRECISION' => null,
				),
				(object) array(
					'COLUMN_NAME'        => 'col_time',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_time_fsp',
					'DATETIME_PRECISION' => '2',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_datetime',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_datetime_fsp',
					'DATETIME_PRECISION' => '3',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_timestamp',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_timestamp_fsp',
					'DATETIME_PRECISION' => '6',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_generated',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_expression_default',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_year',
					'DATETIME_PRECISION' => null,
				),
				(object) array(
					'COLUMN_NAME'        => 'col_int',
					'DATETIME_PRECISION' => null,
				),
			),
			$this->last_result
		);
	}

	public function testConfigurationRepairsStoredDatetimePrecision(): void {
		$this->assertQuery( 'CREATE TABLE _tmp_table (col_date DATE, col_time TIME(2), col_datetime DATETIME, col_timestamp TIMESTAMP(6) NULL)' );

		// Older driver versions stored a zero precision for all temporal columns.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET datetime_precision = 0 WHERE data_type IN ('time', 'datetime', 'timestamp')" );
		$this->reconnectAfterDriverUpgrade();

		$this->assertQuery(
			"SELECT column_name, datetime_precision FROM information_schema.columns WHERE table_name = '_tmp_table' ORDER BY ordinal_position"
		);
		$this->assertEquals(
			array(
				(object) array(
					'COLUMN_NAME'        => 'col_date',
					'DATETIME_PRECISION' => null,
				),
				(object) array(
					'COLUMN_NAME'        => 'col_time',
					'DATETIME_PRECISION' => '2',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_datetime',
					'DATETIME_PRECISION' => '0',
				),
				(object) array(
					'COLUMN_NAME'        => 'col_timestamp',
					'DATETIME_PRECISION' => '6',
				),
			),
			$this->last_result
		);
	}

	public function testShowCreateTableWithTemporalZeroDefaults(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				col_timestamp TIMESTAMP NOT NULL DEFAULT 0,
				col_datetime DATETIME NOT NULL DEFAULT 0,
				col_date DATE NOT NULL DEFAULT 0,
				col_time TIME NOT NULL DEFAULT 0,
				col_year YEAR NOT NULL DEFAULT 0,
				col_datetime_fsp DATETIME(3) NOT NULL DEFAULT 0,
				col_timestamp_fsp TIMESTAMP(6) NOT NULL DEFAULT 0,
				col_time_fsp TIME(2) NOT NULL DEFAULT 0,
				col_decimal_zero DATETIME NOT NULL DEFAULT 0.0,
				col_fraction_zero DATETIME NOT NULL DEFAULT .0,
				col_exponent_zero DATETIME NOT NULL DEFAULT 0e0,
				col_negative_zero DATETIME NOT NULL DEFAULT -0,
				col_positive_zero DATETIME NOT NULL DEFAULT +0,
				col_padded_zero DATETIME NOT NULL DEFAULT 00,
				col_false DATETIME NOT NULL DEFAULT FALSE,
				col_check DATETIME NOT NULL DEFAULT 0 CHECK (col_check < CAST(\'9999-12-31\' AS DATETIME(3))),
				col_string_zero DATETIME NOT NULL DEFAULT \'0\',
				col_time_string_zero TIME NOT NULL DEFAULT \'00\',
				col_year_false YEAR NOT NULL DEFAULT FALSE,
				col_year_string_zero YEAR NOT NULL DEFAULT \'0\',
				col_year_string_double_zero YEAR NOT NULL DEFAULT \'00\',
				col_expression DATETIME NOT NULL DEFAULT (0),
				col_int INT NOT NULL DEFAULT 0,
				col_varchar VARCHAR(10) NOT NULL DEFAULT \'0\'
			)'
		);

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_table` (',
					"  `col_timestamp` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_datetime` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_date` date NOT NULL DEFAULT '0000-00-00',",
					"  `col_time` time NOT NULL DEFAULT '00:00:00',",
					"  `col_year` year NOT NULL DEFAULT '0000',",
					"  `col_datetime_fsp` datetime(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000',",
					"  `col_timestamp_fsp` timestamp(6) NOT NULL DEFAULT '0000-00-00 00:00:00.000000',",
					"  `col_time_fsp` time(2) NOT NULL DEFAULT '00:00:00.00',",
					"  `col_decimal_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_fraction_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_exponent_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_negative_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_positive_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_padded_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_false` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_check` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_string_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `col_time_string_zero` time NOT NULL DEFAULT '00:00:00',",
					"  `col_year_false` year NOT NULL DEFAULT '0000',",
					"  `col_year_string_zero` year NOT NULL DEFAULT '0',",
					"  `col_year_string_double_zero` year NOT NULL DEFAULT '00',",
					'  `col_expression` datetime NOT NULL DEFAULT (0),',
					"  `col_int` int NOT NULL DEFAULT '0',",
					"  `col_varchar` varchar(10) NOT NULL DEFAULT '0',",
					"  CONSTRAINT `_tmp_table_chk_1` CHECK (col_check < CAST('9999-12-31' AS DATETIME(3)))",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);

		$this->assertQuery(
			"SELECT column_name, column_default FROM information_schema.columns WHERE table_name = '_tmp_table' AND column_name IN ('col_timestamp', 'col_date', 'col_time_fsp') ORDER BY ordinal_position"
		);
		$this->assertEquals(
			array(
				(object) array(
					'COLUMN_NAME'    => 'col_timestamp',
					'COLUMN_DEFAULT' => '0000-00-00 00:00:00',
				),
				(object) array(
					'COLUMN_NAME'    => 'col_date',
					'COLUMN_DEFAULT' => '0000-00-00',
				),
				(object) array(
					'COLUMN_NAME'    => 'col_time_fsp',
					'COLUMN_DEFAULT' => '00:00:00.00',
				),
			),
			$this->last_result
		);
	}

	public function testInsertUsesTemporalZeroDefaults(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id INT NOT NULL,
				created_at TIMESTAMP NOT NULL DEFAULT 0,
				created_at_fsp DATETIME(3) NOT NULL DEFAULT 0,
				updated_on DATE NOT NULL DEFAULT FALSE
			)'
		);

		// Strict SQL mode.
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1)' );

		// Non-strict SQL mode.
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (2)' );

		$this->assertQuery( 'SELECT * FROM _tmp_table ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id'             => '1',
					'created_at'     => '0000-00-00 00:00:00',
					'created_at_fsp' => '0000-00-00 00:00:00.000',
					'updated_on'     => '0000-00-00',
				),
				(object) array(
					'id'             => '2',
					'created_at'     => '0000-00-00 00:00:00',
					'created_at_fsp' => '0000-00-00 00:00:00.000',
					'updated_on'     => '0000-00-00',
				),
			),
			$this->last_result
		);
	}

	public function testAlterTableWithTemporalZeroDefaults(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id INT NOT NULL,
				modified_at DATETIME NOT NULL,
				published_at DATETIME(3) NOT NULL,
				updated_on DATE NOT NULL,
				duration TIME(2) NOT NULL,
				year_number YEAR NOT NULL,
				year_string YEAR NOT NULL,
				parenthesized_zero DATETIME NOT NULL,
				false_value DATETIME NOT NULL,
				string_zero TIME NOT NULL
			)'
		);
		$this->assertQuery( 'ALTER TABLE _tmp_table ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT 0' );
		$this->assertQuery( 'ALTER TABLE _tmp_table MODIFY COLUMN modified_at DATETIME NOT NULL DEFAULT 0' );
		$this->assertQuery(
			"ALTER TABLE _tmp_table
				ALTER COLUMN published_at SET DEFAULT 0,
				ALTER COLUMN updated_on SET DEFAULT 0,
				ALTER COLUMN duration SET DEFAULT 0,
				ALTER COLUMN year_number SET DEFAULT 0,
				ALTER COLUMN year_string SET DEFAULT '0',
				ALTER COLUMN parenthesized_zero SET DEFAULT (0),
				ALTER COLUMN false_value SET DEFAULT FALSE,
				ALTER COLUMN string_zero SET DEFAULT '0'"
		);

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_table` (',
					'  `id` int NOT NULL,',
					"  `modified_at` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `published_at` datetime(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000',",
					"  `updated_on` date NOT NULL DEFAULT '0000-00-00',",
					"  `duration` time(2) NOT NULL DEFAULT '00:00:00.00',",
					"  `year_number` year NOT NULL DEFAULT '0000',",
					"  `year_string` year NOT NULL DEFAULT '0',",
					"  `parenthesized_zero` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `false_value` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `string_zero` time NOT NULL DEFAULT '00:00:00',",
					"  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00'",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);
	}

	public function testConfigurationNormalizesStoredTemporalZeroDefaults(): void {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				id INT NOT NULL DEFAULT 0,
				created_at TIMESTAMP NOT NULL DEFAULT 0,
				created_at_fsp DATETIME(3) NOT NULL DEFAULT 0,
				updated_on DATE NOT NULL DEFAULT 0,
				duration TIME(2) NOT NULL DEFAULT 0,
				year_number YEAR NOT NULL DEFAULT 0,
				year_string YEAR NOT NULL DEFAULT '0',
				expression DATETIME NOT NULL DEFAULT (0),
				label VARCHAR(20) NOT NULL DEFAULT 0
			)"
		);

		// Store the defaults verbatim and a zero precision, as older driver versions
		// did, and apply them to the SQLite table. Then, insert a row with them, and
		// a row with other values.
		$this->sqlite->exec(
			"UPDATE _wp_sqlite_mysql_information_schema_columns
			SET
				column_default = '0',
				datetime_precision = CASE WHEN datetime_precision IS NULL THEN NULL ELSE 0 END
			WHERE table_name = '_tmp_table'"
		);
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_table' );
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1)' );
		$this->assertQuery(
			"INSERT INTO _tmp_table (id, created_at, created_at_fsp, updated_on, duration)
			VALUES (2, '2020-01-02 03:04:05', '2020-01-02 03:04:05', '2020-01-02', '01:02:03')"
		);

		$this->reconnectAfterDriverUpgrade();

		// YEAR and expression defaults are not normalized.
		$expected_create_table = implode(
			"\n",
			array(
				'CREATE TABLE `_tmp_table` (',
				"  `id` int NOT NULL DEFAULT '0',",
				"  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
				"  `created_at_fsp` datetime(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000',",
				"  `updated_on` date NOT NULL DEFAULT '0000-00-00',",
				"  `duration` time(2) NOT NULL DEFAULT '00:00:00.00',",
				"  `year_number` year NOT NULL DEFAULT '0',",
				"  `year_string` year NOT NULL DEFAULT '0',",
				'  `expression` datetime NOT NULL DEFAULT (0),',
				"  `label` varchar(20) NOT NULL DEFAULT '0'",
				') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			)
		);
		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame( $expected_create_table, $this->last_result[0]->{'Create Table'} );

		// The existing row with the old defaults gets the zero values, while the
		// other existing row is unchanged. New rows get the normalized defaults
		// in both strict and non-strict SQL mode.
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (3)' );
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (4)' );
		$expected_rows_query = 'SELECT id, created_at, created_at_fsp, updated_on, duration FROM _tmp_table ORDER BY id';
		$expected_rows       = array(
			(object) array(
				'id'             => '1',
				'created_at'     => '0000-00-00 00:00:00',
				'created_at_fsp' => '0000-00-00 00:00:00.000',
				'updated_on'     => '0000-00-00',
				'duration'       => '00:00:00.00',
			),
			(object) array(
				'id'             => '2',
				'created_at'     => '2020-01-02 03:04:05',
				'created_at_fsp' => '2020-01-02 03:04:05',
				'updated_on'     => '2020-01-02',
				'duration'       => '01:02:03',
			),
			(object) array(
				'id'             => '3',
				'created_at'     => '0000-00-00 00:00:00',
				'created_at_fsp' => '0000-00-00 00:00:00.000',
				'updated_on'     => '0000-00-00',
				'duration'       => '00:00:00.00',
			),
			(object) array(
				'id'             => '4',
				'created_at'     => '0000-00-00 00:00:00',
				'created_at_fsp' => '0000-00-00 00:00:00.000',
				'updated_on'     => '0000-00-00',
				'duration'       => '00:00:00.00',
			),
		);
		$this->assertQuery( $expected_rows_query );
		$this->assertEquals( $expected_rows, $this->last_result );

		// The existing row keeps the YEAR and expression values, as their defaults are not normalized.
		$this->assertQuery( 'SELECT year_number, year_string, expression FROM _tmp_table WHERE id = 1' );
		$this->assertEquals(
			array(
				(object) array(
					'year_number' => '0',
					'year_string' => '0',
					'expression'  => '0',
				),
			),
			$this->last_result
		);

		// Configuring the database again changes nothing.
		$this->reconnectAfterDriverUpgrade();
		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame( $expected_create_table, $this->last_result[0]->{'Create Table'} );
		$this->assertQuery( $expected_rows_query );
		$this->assertEquals( $expected_rows, $this->last_result );
	}

	public function testConfigurationPreservesAutoIncrementWhenNormalizingTemporalZeroDefaults(): void {
		$this->assertQuery( 'CREATE TABLE _tmp_table (id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT 0)' );
		$this->assertQuery( 'CREATE TABLE _tmp_empty (id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT 0)' );
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0' WHERE table_name IN ('_tmp_table', '_tmp_empty') AND column_name = 'created_at'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_table, _tmp_empty' );
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1), (2), (3)' );
		$this->assertQuery( 'DELETE FROM _tmp_table WHERE id = 3' );
		$this->assertQuery( 'ALTER TABLE _tmp_empty AUTO_INCREMENT = 1000' );

		$this->reconnectAfterDriverUpgrade();

		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (NULL)' );
		$this->assertSame( '4', $this->assertQuery( 'SELECT MAX(id) AS id FROM _tmp_table' )[0]->id );
		$this->assertQuery( 'INSERT INTO _tmp_empty (id) VALUES (NULL)' );
		$this->assertSame( '1000', $this->assertQuery( 'SELECT id FROM _tmp_empty' )[0]->id );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT created_at FROM _tmp_empty' )[0]->created_at );
	}

	public function testConfigurationNormalizesStoredTemporalZeroValuesWithoutRunningTriggers(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id INT NOT NULL,
				created_at TIMESTAMP NOT NULL DEFAULT 0,
				updated_at TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);

		// Store the default verbatim, as older driver versions did, and apply it to the SQLite table.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0' WHERE table_name = '_tmp_table' AND column_name = 'created_at'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_table' );
		$this->assertQuery( "INSERT INTO _tmp_table (id, updated_at) VALUES (1, '2020-01-02 03:04:05')" );

		// Create the ON UPDATE CURRENT_TIMESTAMP trigger, as older driver versions did.
		$this->createOnUpdateTrigger( '_tmp_table', 'updated_at' );

		// Updating the stored zero doesn't run the ON UPDATE CURRENT_TIMESTAMP trigger.
		$this->reconnectAfterDriverUpgrade();
		$this->assertQuery( 'SELECT created_at, updated_at FROM _tmp_table' );
		$this->assertEquals(
			array(
				(object) array(
					'created_at' => '0000-00-00 00:00:00',
					'updated_at' => '2020-01-02 03:04:05',
				),
			),
			$this->last_result
		);

		// The recreated table has no trigger, and UPDATE emulates ON UPDATE CURRENT_TIMESTAMP.
		$this->assertSame(
			array(),
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'trigger'" )->fetchAll( PDO::FETCH_COLUMN )
		);
		$this->assertQuery( 'UPDATE _tmp_table SET id = 2' );
		$this->assertQuery( 'SELECT updated_at FROM _tmp_table' );
		$this->assertNotSame( '2020-01-02 03:04:05', $this->last_result[0]->updated_at );
	}

	/**
	 * @dataProvider migrationDriverVersions
	 */
	public function testConfigurationRunsMigrationsOnlyForOlderDriverVersions(
		string $saved_version,
		string $expected_default,
		string $expected_precision
	): void {
		// Store the default verbatim and a zero precision, as older driver versions
		// did, and apply them to the SQLite table.
		$this->assertQuery( 'CREATE TABLE _tmp_table (created_at DATETIME(3) NOT NULL DEFAULT 0)' );
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0', datetime_precision = 0 WHERE table_name = '_tmp_table'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_table' );

		// Configure the database as if it was last configured by the given driver version.
		$this->sqlite->exec(
			sprintf(
				"UPDATE %s SET value = '%s' WHERE name = '%s'",
				WP_MySQL_On_SQLite::GLOBAL_VARIABLES_TABLE_NAME,
				$saved_version,
				WP_MySQL_On_SQLite::DRIVER_VERSION_VARIABLE_NAME
			)
		);
		$configurator = new WP_SQLite_Configurator(
			$this->engine,
			new WP_SQLite_Information_Schema_Builder(
				WP_MySQL_On_SQLite::RESERVED_PREFIX,
				$this->engine->get_connection(),
				WP_MySQL_On_SQLite::DEFAULT_MYSQL_VERSION
			)
		);
		$configurator->configure_database();

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_table` (',
					"  `created_at` datetime(3) NOT NULL DEFAULT '$expected_default'",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);
		$this->assertQuery( "SELECT datetime_precision FROM information_schema.columns WHERE table_name = '_tmp_table'" );
		$this->assertSame( $expected_precision, $this->last_result[0]->DATETIME_PRECISION );
	}

	public static function migrationDriverVersions(): array {
		return array(
			'migrated from 3.1.1'     => array( '3.1.1', '0000-00-00 00:00:00.000', '3' ),
			'not migrated from 3.1.2' => array( '3.1.2', '0', '0' ),
		);
	}

	public function testConfigurationDropsOnUpdateCurrentTimestampTriggers(): void {
		$this->assertQuery(
			'CREATE TABLE _tmp_table (
				id INT PRIMARY KEY,
				n INT,
				updated_at TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP
			)'
		);
		$this->assertQuery(
			"INSERT INTO _tmp_table VALUES
				(1, 1, '2000-01-01 00:00:00'),
				(2, 1, '2000-01-01 00:00:00')"
		);

		// Create the trigger, as older driver versions did, and a user trigger.
		$this->createOnUpdateTrigger( '_tmp_table', 'updated_at' );
		$this->sqlite->exec( 'CREATE TRIGGER `_tmp_table_updated_at_on_update` AFTER UPDATE ON `_tmp_table` BEGIN SELECT 1; END' );

		// Only the driver trigger is dropped.
		$this->reconnectAfterDriverUpgrade();
		$this->assertSame(
			array( '_tmp_table_updated_at_on_update' ),
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'trigger'" )->fetchAll( PDO::FETCH_COLUMN )
		);

		// UPDATE emulates ON UPDATE CURRENT_TIMESTAMP as MySQL does.
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( 'UPDATE _tmp_table SET n = 2 WHERE id = 1' );
		$this->assertQuery( 'UPDATE _tmp_table SET n = 1 WHERE id = 2' );
		$this->assertSame(
			array( $now, '2000-01-01 00:00:00' ),
			$this->getOnUpdateTimestamps( 'SELECT updated_at FROM _tmp_table ORDER BY id', $now )
		);
	}

	/**
	 * @dataProvider onUpdateTriggerMigrationDriverVersions
	 */
	public function testConfigurationDropsOnUpdateCurrentTimestampTriggersOnlyForOlderDriverVersions(
		string $saved_version,
		array $expected_triggers,
		bool $legacy = false
	): void {
		$this->assertQuery( 'CREATE TABLE _tmp_table (id INT, updated_at TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP)' );
		$this->createOnUpdateTrigger( '_tmp_table', 'updated_at', $legacy );

		// Configure the database as if it was last configured by the given driver version.
		$this->sqlite->exec(
			sprintf(
				"UPDATE %s SET value = '%s' WHERE name = '%s'",
				WP_MySQL_On_SQLite::GLOBAL_VARIABLES_TABLE_NAME,
				$saved_version,
				WP_MySQL_On_SQLite::DRIVER_VERSION_VARIABLE_NAME
			)
		);
		$configurator = new WP_SQLite_Configurator(
			$this->engine,
			new WP_SQLite_Information_Schema_Builder(
				WP_MySQL_On_SQLite::RESERVED_PREFIX,
				$this->engine->get_connection(),
				WP_MySQL_On_SQLite::DEFAULT_MYSQL_VERSION
			)
		);
		$configurator->configure_database();

		$this->assertSame(
			$expected_triggers,
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'trigger'" )->fetchAll( PDO::FETCH_COLUMN )
		);
	}

	public static function onUpdateTriggerMigrationDriverVersions(): array {
		return array(
			'migrated from 3.1.1'     => array( '3.1.1', array() ),
			'not migrated from 3.1.2' => array( '3.1.2', array( '_wp_sqlite__tmp_table_updated_at_on_update' ) ),
			'legacy from 3.1.1'       => array( '3.1.1', array(), true ),
			'legacy from 3.1.2'       => array( '3.1.2', array( '___tmp_table_updated_at_on_update__' ), true ),
		);
	}

	/**
	 * @dataProvider legacyOnUpdateTriggerMigrations
	 */
	public function testConfigurationMigratesLegacyOnUpdateTriggers( bool $already_reconstructed, string $rebuild_query ): void {
		// Reproduce the table, type cache, and triggers created by the legacy driver.
		$this->sqlite->exec(
			'CREATE TABLE _mysql_data_types_cache (
				`table` TEXT NOT NULL,
				`column_or_index` TEXT NOT NULL,
				`mysql_type` TEXT NOT NULL,
				PRIMARY KEY (`table`, `column_or_index`)
			)'
		);
		$this->sqlite->exec(
			"INSERT INTO _mysql_data_types_cache VALUES
				('legacy_timestamps', 'id', 'int'),
				('legacy_timestamps', 'n', 'int'),
				('legacy_timestamps', 'zero_default', 'timestamp'),
				('legacy_timestamps', 'generated_default', 'datetime'),
				('legacy_timestamps', 'nullable', 'timestamp')"
		);
		$this->sqlite->exec(
			'CREATE TABLE legacy_timestamps (
				id INTEGER PRIMARY KEY,
				n INTEGER,
				zero_default TEXT NOT NULL DEFAULT 0,
				generated_default TEXT DEFAULT CURRENT_TIMESTAMP,
				nullable TEXT
			)'
		);
		foreach ( range( 1, 5 ) as $id ) {
			$this->sqlite->exec(
				"INSERT INTO legacy_timestamps VALUES ($id, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00')"
			);
		}
		$this->sqlite->exec( 'UPDATE legacy_timestamps SET zero_default = 0 WHERE id = 5' );
		foreach ( array( 'zero_default', 'generated_default', 'nullable' ) as $column ) {
			$this->createOnUpdateTrigger( 'legacy_timestamps', $column, true );
		}

		if ( $already_reconstructed ) {
			// Earlier AST versions reconstructed the table but missed ON UPDATE metadata.
			$reconstructor = new WP_SQLite_Information_Schema_Reconstructor(
				$this->engine,
				new WP_SQLite_Information_Schema_Builder(
					WP_MySQL_On_SQLite::RESERVED_PREFIX,
					$this->engine->get_connection(),
					WP_MySQL_On_SQLite::DEFAULT_MYSQL_VERSION
				)
			);
			$reconstructor->ensure_correct_information_schema();
		}

		// Recover ON UPDATE before the zero-default migration rebuilds the table.
		$this->reconnectAfterDriverUpgrade();
		$this->assertQuery( 'SELECT zero_default, generated_default, nullable FROM legacy_timestamps WHERE id = 5' );
		$this->assertEquals(
			array(
				(object) array(
					'zero_default'      => '0000-00-00 00:00:00',
					'generated_default' => '2000-01-01 00:00:00',
					'nullable'          => '2000-01-01 00:00:00',
				),
			),
			$this->last_result
		);
		$this->assertSame(
			array(),
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'trigger'" )->fetchAll( PDO::FETCH_COLUMN )
		);

		// Repeated configuration must preserve other EXTRA flags without duplicating ON UPDATE.
		$this->reconnectAfterDriverUpgrade();
		$this->assertQuery( "SELECT extra FROM information_schema.columns WHERE table_name = 'legacy_timestamps' AND column_name != 'id' AND column_name != 'n' ORDER BY ordinal_position" );
		$this->assertSame(
			array( 'on update CURRENT_TIMESTAMP', 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP', 'on update CURRENT_TIMESTAMP' ),
			array_column( $this->last_result, 'EXTRA' )
		);

		if ( '' !== $rebuild_query ) {
			$this->assertQuery( $rebuild_query );
		}
		$this->assertQuery( 'SHOW CREATE TABLE legacy_timestamps' );
		$this->assertSame( 3, substr_count( $this->last_result[0]->{'Create Table'}, 'ON UPDATE CURRENT_TIMESTAMP' ) );

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( 'UPDATE legacy_timestamps SET n = 2 WHERE id IN (1, 5)' );
		$this->assertQuery( 'UPDATE legacy_timestamps SET n = n WHERE id = 2' );
		$this->assertQuery( 'UPDATE legacy_timestamps SET n = 2, zero_default = zero_default, generated_default = generated_default, nullable = nullable WHERE id = 3' );
		$this->assertQuery( "UPDATE legacy_timestamps SET zero_default = '2001-01-01 00:00:00', generated_default = '2001-01-01 00:00:00', nullable = '2001-01-01 00:00:00' WHERE id = 4" );
		foreach ( array( 'zero_default', 'generated_default', 'nullable' ) as $column ) {
			$this->assertSame(
				array( $now, '2000-01-01 00:00:00', '2000-01-01 00:00:00', '2001-01-01 00:00:00', $now ),
				$this->getOnUpdateTimestamps( "SELECT $column FROM legacy_timestamps ORDER BY id", $now )
			);
		}
	}

	public static function legacyOnUpdateTriggerMigrations(): array {
		$cases = array();
		foreach ( array( false, true ) as $already_reconstructed ) {
			foreach ( array( '', 'ALTER TABLE legacy_timestamps ADD COLUMN note TEXT', 'OPTIMIZE TABLE legacy_timestamps', 'REPAIR TABLE legacy_timestamps' ) as $query ) {
				$name           = ( $already_reconstructed ? 'existing metadata: ' : 'reconstructed metadata: ' ) . $query;
				$cases[ $name ] = array( $already_reconstructed, $query );
			}
		}
		return $cases;
	}

	public function testConfigurationMigratesLegacyOnUpdateTriggersWithQuotedNames(): void {
		$table         = 'Legacy_`"table';
		$column        = 'Updated_`"at';
		$connection    = $this->engine->get_connection();
		$quoted_table  = $connection->quote_identifier( $table );
		$quoted_column = $connection->quote_identifier( $column );
		$this->assertQuery( "CREATE TABLE $quoted_table (id INT, $quoted_column TIMESTAMP NULL)" );
		$this->assertQuery( "INSERT INTO $quoted_table VALUES (1, '2000-01-01 00:00:00')" );
		$this->createOnUpdateTrigger( strtoupper( $table ), strtoupper( $column ), true );
		$this->createOnUpdateTrigger( $table, $column );

		// Similar names and a matching name on a different table are user triggers.
		$this->sqlite->exec( "CREATE TRIGGER `__legacy_user_on_update__suffix` AFTER UPDATE ON $quoted_table BEGIN SELECT 1; END" );
		$this->assertQuery( 'CREATE TABLE other_table (updated_at TIMESTAMP NULL)' );
		$this->sqlite->exec( "CREATE TRIGGER `__other_table_updated_at_on_update__` AFTER UPDATE ON $quoted_table BEGIN SELECT 1; END" );

		// A temporary trigger with the same name must not hide the main trigger.
		$temp_trigger = $connection->quote_identifier( '__' . strtoupper( $table ) . '_' . strtoupper( $column ) . '_on_update__' );
		$this->sqlite->exec( "CREATE TEMP TRIGGER $temp_trigger AFTER UPDATE ON $quoted_table BEGIN SELECT 1; END" );
		$this->reconnectAfterDriverUpgrade();
		$this->assertSame(
			array( '__legacy_user_on_update__suffix', '__other_table_updated_at_on_update__' ),
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'trigger' ORDER BY name" )->fetchAll( PDO::FETCH_COLUMN )
		);
		$this->assertSame( '1', (string) $this->sqlite->query( "SELECT COUNT(*) FROM sqlite_temp_master WHERE type = 'trigger'" )->fetchColumn() );
		$this->assertQuery( "SELECT extra FROM information_schema.columns WHERE table_name = 'other_table'" );
		$this->assertSame( '', $this->last_result[0]->EXTRA );

		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertQuery( "UPDATE $quoted_table SET id = 2" );
		$this->assertSame( array( $now ), $this->getOnUpdateTimestamps( "SELECT $quoted_column FROM $quoted_table", $now ) );
		$this->assertQuery( "UPDATE $quoted_table SET $quoted_column = '2001-01-01 00:00:00'" );
		$this->assertSame( array( '2001-01-01 00:00:00' ), $this->getOnUpdateTimestamps( "SELECT $quoted_column FROM $quoted_table", $now ) );
	}

	public function testConfigurationNormalizesStoredTemporalZeroDefaultsOfReferencedTable(): void {
		$this->assertQuery( 'CREATE TABLE _tmp_parent (id INT PRIMARY KEY, created_at TIMESTAMP NOT NULL DEFAULT 0)' );
		$this->assertQuery( 'CREATE TABLE _tmp_cascade (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY (parent_id) REFERENCES _tmp_parent (id) ON DELETE CASCADE)' );
		$this->assertQuery( 'CREATE TABLE _tmp_no_action (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY (parent_id) REFERENCES _tmp_parent (id))' );

		// Store the default verbatim, as older driver versions did, and apply it to the SQLite table.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0' WHERE table_name = '_tmp_parent' AND column_name = 'created_at'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_parent' );

		$this->assertQuery( 'INSERT INTO _tmp_parent (id) VALUES (1), (2)' );
		$this->assertQuery( 'INSERT INTO _tmp_cascade (id, parent_id) VALUES (1, 1), (2, 2)' );
		$this->assertQuery( 'INSERT INTO _tmp_no_action (id, parent_id) VALUES (1, 1)' );

		// Recreating the parent table must not trigger the foreign key actions.
		$this->reconnectAfterDriverUpgrade();

		$this->assertQuery( 'SHOW CREATE TABLE _tmp_parent' );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_parent` (',
					'  `id` int NOT NULL,',
					"  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
					'  PRIMARY KEY (`id`)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);
		$this->assertQuery( 'SELECT id, parent_id FROM _tmp_cascade ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id'        => '1',
					'parent_id' => '1',
				),
				(object) array(
					'id'        => '2',
					'parent_id' => '2',
				),
			),
			$this->last_result
		);
		$this->assertQuery( 'SELECT COUNT(*) AS count FROM _tmp_no_action' );
		$this->assertSame( '1', $this->last_result[0]->count );

		// Foreign keys are enforced again.
		$this->assertQueryError(
			'DELETE FROM _tmp_parent WHERE id = 1',
			'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed'
		);
		$this->assertQuery( 'DELETE FROM _tmp_parent WHERE id = 2' );
		$this->assertQuery( 'SELECT id FROM _tmp_cascade' );
		$this->assertEquals( array( (object) array( 'id' => '1' ) ), $this->last_result );
	}

	public function testConfigurationNormalizesTemporalZeroDefaultsOfReconstructedTable(): void {
		// A table created by the legacy SQLite driver, with no information schema data.
		$this->sqlite->exec(
			'CREATE TABLE _mysql_data_types_cache (
				`table` TEXT NOT NULL,
				`column_or_index` TEXT NOT NULL,
				`mysql_type` TEXT NOT NULL,
				PRIMARY KEY(`table`, `column_or_index`)
			)'
		);
		$this->sqlite->exec(
			"INSERT INTO _mysql_data_types_cache VALUES
				('_tmp_table', 'id', 'int'),
				('_tmp_table', 'created_at', 'timestamp'),
				('_tmp_table', 'created_at_fsp', 'datetime(3)'),
				('_tmp_table', 'updated_on', 'date'),
				('_tmp_table', 'year_number', 'year'),
				('_tmp_table', 'year_string', 'year'),
				('_tmp_double_quoted', 'id', 'int'),
				('_tmp_double_quoted', 'created_at', 'timestamp'),
				('_tmp_number_forms', 'id', 'int'),
				('_tmp_number_forms', 'negative_zero', 'datetime'),
				('_tmp_number_forms', 'decimal_zero', 'datetime')"
		);
		$this->sqlite->exec(
			"CREATE TABLE _tmp_table (
				id INTEGER,
				created_at TEXT NOT NULL DEFAULT 0,
				created_at_fsp TEXT NOT NULL DEFAULT 0,
				updated_on TEXT NOT NULL DEFAULT '0',
				year_number TEXT NOT NULL DEFAULT 0,
				year_string TEXT NOT NULL DEFAULT '0'
			)"
		);
		$this->sqlite->exec( 'INSERT INTO _tmp_table (id) VALUES (1)' );

		// A double-quoted SQLite default is a string as well.
		$this->sqlite->exec( 'CREATE TABLE _tmp_double_quoted (id INTEGER, created_at TEXT NOT NULL DEFAULT "0")' );
		$this->sqlite->exec( 'INSERT INTO _tmp_double_quoted (id) VALUES (1)' );

		// Rows store numeric defaults as converted by the column affinity, e.g., -0 as '0'.
		$this->sqlite->exec( 'CREATE TABLE _tmp_number_forms (id INTEGER, negative_zero TEXT NOT NULL DEFAULT -0, decimal_zero TEXT NOT NULL DEFAULT 0.0)' );
		$this->sqlite->exec( 'INSERT INTO _tmp_number_forms (id) VALUES (1)' );

		// The information schema is reconstructed, and then the defaults are normalized.
		// A string zero of a YEAR column, such as '0', is not normalized.
		$this->reconnectAfterDriverUpgrade();
		$this->assertQuery( 'SHOW CREATE TABLE _tmp_table' );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `_tmp_table` (',
					'  `id` int DEFAULT NULL,',
					"  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
					"  `created_at_fsp` datetime(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000',",
					"  `updated_on` date NOT NULL DEFAULT '0000-00-00',",
					"  `year_number` year NOT NULL DEFAULT '0000',",
					"  `year_string` year NOT NULL DEFAULT '0'",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$this->last_result[0]->{'Create Table'}
		);

		// The existing row gets the zero values, except for the YEAR string zero.
		// New rows get the normalized defaults.
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (2)' );
		$this->assertQuery( 'SELECT * FROM _tmp_table ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id'             => '1',
					'created_at'     => '0000-00-00 00:00:00',
					'created_at_fsp' => '0000-00-00 00:00:00.000',
					'updated_on'     => '0000-00-00',
					'year_number'    => '0000',
					'year_string'    => '0',
				),
				(object) array(
					'id'             => '2',
					'created_at'     => '0000-00-00 00:00:00',
					'created_at_fsp' => '0000-00-00 00:00:00.000',
					'updated_on'     => '0000-00-00',
					'year_number'    => '0000',
					'year_string'    => '0',
				),
			),
			$this->last_result
		);

		$this->assertQuery( 'INSERT INTO _tmp_double_quoted (id) VALUES (2)' );
		$this->assertQuery( 'SELECT id, created_at FROM _tmp_double_quoted ORDER BY id' );
		$this->assertEquals(
			array(
				(object) array(
					'id'         => '1',
					'created_at' => '0000-00-00 00:00:00',
				),
				(object) array(
					'id'         => '2',
					'created_at' => '0000-00-00 00:00:00',
				),
			),
			$this->last_result
		);

		$this->assertQuery( 'SELECT negative_zero, decimal_zero FROM _tmp_number_forms' );
		$this->assertEquals(
			array(
				(object) array(
					'negative_zero' => '0000-00-00 00:00:00',
					'decimal_zero'  => '0000-00-00 00:00:00',
				),
			),
			$this->last_result
		);
	}

	public function testConfigurationRollsBackWhenRecreatingTableFails(): void {
		$this->assertQuery( 'CREATE TABLE _tmp_recreated (id INT, created_at TIMESTAMP NOT NULL DEFAULT 0)' );
		$this->assertQuery( 'CREATE TABLE _tmp_failing (id INT, created_at TIMESTAMP NOT NULL DEFAULT 0)' );
		$this->assertQuery( 'INSERT INTO _tmp_failing (id) VALUES (NULL)' );

		// Store the defaults verbatim, as older driver versions did, and apply them to the SQLite tables.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0' WHERE table_name IN ('_tmp_recreated', '_tmp_failing') AND column_name = 'created_at'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_recreated, _tmp_failing' );

		// Make recreating the second table fail, as its data doesn't match the information schema.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET is_nullable = 'NO' WHERE table_name = '_tmp_failing' AND column_name = 'id'" );

		// Trigger removal and recovered ON UPDATE metadata must also roll back.
		$this->createOnUpdateTrigger( '_tmp_recreated', 'created_at', true );
		$sqlite_schema_query = "SELECT sql FROM sqlite_master WHERE tbl_name IN ('_tmp_recreated', '_tmp_failing') ORDER BY name";
		$sqlite_schema       = $this->sqlite->query( $sqlite_schema_query )->fetchAll( PDO::FETCH_COLUMN );

		$exception = null;
		try {
			$this->reconnectAfterDriverUpgrade();
		} catch ( Throwable $e ) {
			$exception = $e;
		}
		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertStringContainsString( 'Failed to recreate table "_tmp_failing"', $exception->getMessage() );
		$this->assertStringContainsString( 'NOT NULL constraint failed', $exception->getMessage() );

		// All configuration changes are rolled back, including the recreated table.
		$this->assertSame( '0.0.0', $this->engine->get_saved_driver_version() );
		$this->assertSame( $sqlite_schema, $this->sqlite->query( $sqlite_schema_query )->fetchAll( PDO::FETCH_COLUMN ) );
		$this->assertQuery( "SELECT table_name, column_default, extra FROM information_schema.columns WHERE column_name = 'created_at' ORDER BY table_name" );
		$this->assertEquals(
			array(
				(object) array(
					'TABLE_NAME'     => '_tmp_failing',
					'COLUMN_DEFAULT' => '0',
					'EXTRA'          => '',
				),
				(object) array(
					'TABLE_NAME'     => '_tmp_recreated',
					'COLUMN_DEFAULT' => '0',
					'EXTRA'          => '',
				),
			),
			$this->last_result
		);

		// Foreign keys are enabled again.
		$this->assertSame( 1, (int) $this->sqlite->query( 'PRAGMA foreign_keys' )->fetchColumn() );
	}

	public function testConfigurationKeepsTransactionOfSharedConnection(): void {
		// The configuration can't start its transaction within an active one.
		$this->sqlite->beginTransaction();
		$this->sqlite->exec( "INSERT INTO _options (option_name, option_value) VALUES ('name', 'value')" );
		$error = '';
		try {
			$this->reconnectAfterDriverUpgrade();
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}
		$this->assertStringContainsString( 'cannot start a transaction within a transaction', $error );

		// The failed configuration must not roll back the active transaction.
		$this->assertTrue( $this->sqlite->inTransaction() );
		$this->assertSame( 1, (int) $this->sqlite->query( "SELECT COUNT(*) FROM _options WHERE option_name = 'name'" )->fetchColumn() );
		$this->sqlite->rollBack();
	}

	public function testConfigurationRecreatesTablesWithDriverSubclass(): void {
		$this->assertQuery( 'CREATE TABLE _tmp_table (id INT, created_at TIMESTAMP NOT NULL DEFAULT 0)' );

		// Store the default verbatim, as older driver versions did, and apply it to the SQLite table.
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET column_default = '0' WHERE table_name = '_tmp_table' AND column_name = 'created_at'" );
		$this->assertQuery( 'OPTIMIZE TABLE _tmp_table' );

		// Configure the database again, using a driver subclass.
		$this->sqlite->exec(
			sprintf(
				"UPDATE %s SET value = '0.0.0' WHERE name = '%s'",
				WP_MySQL_On_SQLite::GLOBAL_VARIABLES_TABLE_NAME,
				WP_MySQL_On_SQLite::DRIVER_VERSION_VARIABLE_NAME
			)
		);
		$this->engine = new class(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array( 'sqlite_pdo' => $this->sqlite )
		) extends WP_MySQL_On_SQLite {};
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );

		// The table was recreated, so new rows get the normalized default.
		$this->assertQuery( 'INSERT INTO _tmp_table (id) VALUES (1)' );
		$this->assertQuery( 'SELECT created_at FROM _tmp_table' );
		$this->assertSame( '0000-00-00 00:00:00', $this->last_result[0]->created_at );
	}

	public function testShowCreateTableWithEmptyDatetimeDefault() {
		$this->assertQuery(
			"CREATE TABLE _tmp_table (
				ID BIGINT PRIMARY KEY AUTO_INCREMENT,
				timestamp1 datetime NOT NULL,
				timestamp2 date NOT NULL,
				timestamp3 time NOT NULL,
				timestamp4 timestamp NOT NULL,
				timestamp5 year NOT NULL,
				notempty1 datetime DEFAULT '1999-12-12 12:12:12',
				notempty2 date DEFAULT '1999-12-12',
				notempty3 time DEFAULT '12:12:12',
				notempty4 year DEFAULT '2024',
				notempty5 timestamp DEFAULT '1999-12-12 12:12:12'
			);"
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp_table;'
		);
		$results = $this->last_result;

		$this->assertEquals(
			"CREATE TABLE `_tmp_table` (
  `ID` bigint NOT NULL AUTO_INCREMENT,
  `timestamp1` datetime NOT NULL,
  `timestamp2` date NOT NULL,
  `timestamp3` time NOT NULL,
  `timestamp4` timestamp NOT NULL,
  `timestamp5` year NOT NULL,
  `notempty1` datetime DEFAULT '1999-12-12 12:12:12',
  `notempty2` date DEFAULT '1999-12-12',
  `notempty3` time DEFAULT '12:12:12',
  `notempty4` year DEFAULT '2024',
  `notempty5` timestamp NULL DEFAULT '1999-12-12 12:12:12',
  PRIMARY KEY (`ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
			$results[0]->{'Create Table'}
		);
	}

	public function testShowCreateTablePreservesKeyLengths() {
		$this->assertQuery(
			'CREATE TABLE _tmp__table (
					`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					`order_id` bigint(20) unsigned DEFAULT NULL,
					`meta_key` varchar(255) DEFAULT NULL,
					`meta_value` text DEFAULT NULL,
					`meta_data` mediumblob DEFAULT NULL,
					PRIMARY KEY (`id`),
					KEY `meta_key_value` (`meta_key`(20),`meta_value`(82)),
					KEY `order_id_meta_key_meta_value` (`order_id`,`meta_key`(100),`meta_value`(82)),
					KEY `order_id_meta_key_meta_data` (`order_id`,`meta_key`(100),`meta_data`(100))
				);'
		);

		$this->assertQuery(
			'SHOW CREATE TABLE _tmp__table;'
		);
		$results = $this->last_result;
		$this->assertEquals(
			'CREATE TABLE `_tmp__table` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `meta_key` varchar(255) DEFAULT NULL,
  `meta_value` text DEFAULT NULL,
  `meta_data` mediumblob DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `meta_key_value` (`meta_key`(20), `meta_value`(82)),
  KEY `order_id_meta_key_meta_value` (`order_id`, `meta_key`(100), `meta_value`(82)),
  KEY `order_id_meta_key_meta_data` (`order_id`, `meta_key`(100), `meta_data`(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$results[0]->{'Create Table'}
		);
	}

	public function testTimestampColumnNamedTimestamp() {
		$this->assertQuery(
			'CREATE TABLE `_tmp_table` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`timestamp` datetime NOT NULL,
				PRIMARY KEY (`id`),
				KEY timestamp (timestamp)
			);'
		);
		$results = $this->assertQuery( 'DESCRIBE _tmp_table;' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'bigint(20) unsigned',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => null,
					'Extra'   => 'auto_increment',
				),
				(object) array(
					'Field'   => 'timestamp',
					'Type'    => 'datetime',
					'Null'    => 'NO',
					'Key'     => 'MUL',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$results
		);
	}

	public function testCompoundPrimaryKeyWithAutoincrement(): void {
		$this->assertQuery(
			'CREATE TABLE t1 (id INT AUTO_INCREMENT, name VARCHAR(32), PRIMARY KEY(id, name))'
		);

		// Ensure auto-increment is working.
		$this->assertQuery( "INSERT INTO t1 (name) VALUES ('A'), ('B'), ('C')" );
		$results = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertEquals(
			array(
				(object) array(
					'id'   => 1,
					'name' => 'A',
				),
				(object) array(
					'id'   => 2,
					'name' => 'B',
				),
				(object) array(
					'id'   => 3,
					'name' => 'C',
				),
			),
			$results
		);

		// Verify the table schema.
		$results = $this->assertQuery( 'SHOW CREATE TABLE t1' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t1` (',
					'  `id` int NOT NULL AUTO_INCREMENT,',
					'  `name` varchar(32) NOT NULL,',
					'  PRIMARY KEY (`id`, `name`)',
					') ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$results[0]->{'Create Table'}
		);

		// Ensure an SQLite index was created for the compound key columns.
		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_list('t1')" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => '_wp_sqlite_t1__primary',
				'unique'  => '1',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCompoundPrimaryKeyWithAutoincrementAndQuotedIdentifiers(): void {
		$this->assertQuery(
			'CREATE TABLE `table ``name` (`id ``col` INT AUTO_INCREMENT, `name ``col` VARCHAR(32), PRIMARY KEY(`id ``col`, `name ``col`))'
		);

		$this->assertQuery( "INSERT INTO `table ``name` (`name ``col`) VALUES ('A'), ('B')" );

		// Rebuilding the table via ALTER TABLE must also quote the generated index identifier.
		$this->assertQuery( 'ALTER TABLE `table ``name` ADD COLUMN extra INT DEFAULT 0' );
		$this->assertQuery( "INSERT INTO `table ``name` (`name ``col`) VALUES ('C')" );

		$results = $this->assertQuery( 'SELECT `id ``col`, `name ``col` FROM `table ``name` ORDER BY `id ``col`' );
		$this->assertEquals(
			array(
				(object) array(
					'id `col'   => '1',
					'name `col' => 'A',
				),
				(object) array(
					'id `col'   => '2',
					'name `col' => 'B',
				),
				(object) array(
					'id `col'   => '3',
					'name `col' => 'C',
				),
			),
			$results
		);

		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_list('table `name')" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertSame( '_wp_sqlite_table `name__primary', $result[0]['name'] );
		$this->assertSame( '1', (string) $result[0]['unique'] );
	}

	/**
	 * @dataProvider getReservedPrefixTestData
	 */
	public function testReservedPrefix( string $query, string $error, bool $ansi_quotes = false ): void {
		if ( $ansi_quotes ) {
			$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		}

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( $error );
		$this->assertQuery( $query );
	}

	public function getReservedPrefixTestData(): array {
		return array(
			array(
				'SELECT * FROM _wp_sqlite_t',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT _wp_sqlite_t FROM t',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT t._wp_sqlite_t FROM t',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'CREATE TABLE _wp_sqlite_t (id INT)',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'ALTER TABLE _wp_sqlite_t ADD COLUMN name TEXT',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'DROP TABLE _wp_sqlite_t',
				"Invalid identifier '_wp_sqlite_t', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT COUNT(*) FROM _WP_SQLITE_mysql_information_schema_tables',
				"Invalid identifier '_WP_SQLITE_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT COUNT(*) FROM _Wp_SqLiTe_mysql_information_schema_tables',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT COUNT(*) FROM `wp`.`_Wp_SqLiTe_mysql_information_schema_tables`',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'SELECT COUNT(*) FROM "_WP_SQLITE_mysql_information_schema_tables"',
				"Invalid identifier '_WP_SQLITE_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
				true,
			),
			array(
				"INSERT INTO _Wp_SqLiTe_global_variables (name, value) VALUES ('test', 'value')",
				"Invalid identifier '_Wp_SqLiTe_global_variables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'DELETE FROM _Wp_SqLiTe_mysql_information_schema_tables',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'DROP TABLE _Wp_SqLiTe_mysql_information_schema_tables',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'TRUNCATE TABLE _Wp_SqLiTe_mysql_information_schema_tables',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'CREATE TEMPORARY TABLE _Wp_SqLiTe_mysql_information_schema_tables (id INT)',
				"Invalid identifier '_Wp_SqLiTe_mysql_information_schema_tables', prefix '_wp_sqlite_' is reserved",
			),
			array(
				'CREATE TABLE _WP_SQLITE_ (id INT)',
				"Invalid identifier '_WP_SQLITE_', prefix '_wp_sqlite_' is reserved",
			),
		);
	}

	public function testReservedPrefixInSavepoint(): void {
		$this->assertQuery( 'START TRANSACTION' );
		$this->assertQueryError(
			'SAVEPOINT _Wp_SqLiTe_savepoint_wrapper',
			"Invalid identifier '_Wp_SqLiTe_savepoint_wrapper', prefix '_wp_sqlite_' is reserved"
		);
		$this->assertTrue( $this->engine->inTransaction() );
		$this->assertQuery( 'ROLLBACK' );
	}

	/**
	 * @dataProvider getReservedForeignKeyIdentifiersTestData
	 */
	public function testReservedForeignKeyIdentifiers( string $query, string $identifier, bool $ansi_quotes = false ): void {
		if ( $ansi_quotes ) {
			$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		}
		$this->assertQuery( 'CREATE TABLE child (n VARCHAR(64))' );
		$this->assertQuery( "INSERT INTO child VALUES ('kept')" );
		$schema = $this->assertQuery( 'SHOW CREATE TABLE child' );

		$this->assertQueryError( $query, "Invalid identifier '$identifier', prefix '_wp_sqlite_' is reserved" );

		$this->assertEquals( $schema, $this->assertQuery( 'SHOW CREATE TABLE child' ) );
		$this->assertEquals( array( (object) array( 'n' => 'kept' ) ), $this->assertQuery( 'SELECT * FROM child' ) );
		$this->assertSame( 0, (int) $this->sqlite->query( "SELECT COUNT(*) FROM sqlite_temp_master WHERE name = 'new_child'" )->fetchColumn() );

		// Rejected references must leave no metadata behind or block later drops.
		$this->assertQuery( 'CREATE TABLE new_child (id INT)' );
		$this->assertQuery( 'DROP TABLE new_child, child' );
	}

	public function getReservedForeignKeyIdentifiersTestData(): array {
		return array(
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES _wp_sqlite_mysql_information_schema_tables (TABLE_NAME))',
				'_wp_sqlite_mysql_information_schema_tables',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES _WP_SQLITE_global_variables (name))',
				'_WP_SQLITE_global_variables',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES `wp`.`_Wp_SqLiTe_mysql_information_schema_tables` (`TABLE_NAME`))',
				'_Wp_SqLiTe_mysql_information_schema_tables',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES "_Wp_SqLiTe_global_variables" ("name"))',
				'_Wp_SqLiTe_global_variables',
				true,
			),
			array(
				'CREATE TEMPORARY TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES _Wp_SqLiTe_mysql_information_schema_tmp_tables (TABLE_NAME))',
				'_Wp_SqLiTe_mysql_information_schema_tmp_tables',
			),
			array(
				'ALTER TABLE child ADD FOREIGN KEY (n) REFERENCES _wp_sqlite_mysql_information_schema_tables (TABLE_NAME)',
				'_wp_sqlite_mysql_information_schema_tables',
			),
			array(
				'ALTER TABLE child ADD COLUMN extra INT, ADD CONSTRAINT fk FOREIGN KEY (n) REFERENCES _Wp_SqLiTe_global_variables (name)',
				'_Wp_SqLiTe_global_variables',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64) REFERENCES _wp_sqlite_global_variables (name))',
				'_wp_sqlite_global_variables',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES _WP_SQLITE_db.parent (n))',
				'_WP_SQLITE_db',
			),
			array(
				'CREATE TABLE new_child (n VARCHAR(64), FOREIGN KEY (n) REFERENCES child (_Wp_SqLiTe_column))',
				'_Wp_SqLiTe_column',
			),
		);
	}

	public function testForeignKeyWithSimilarPrefix(): void {
		$this->assertQuery( 'CREATE TABLE `_WP_SQLITE` (n VARCHAR(64) PRIMARY KEY)' );
		$this->assertQuery( "INSERT INTO `_WP_SQLITE` VALUES ('_wp_sqlite_t')" );
		$this->assertQuery(
			"CREATE TABLE child (
				id INT,
				n VARCHAR(64) DEFAULT '_wp_sqlite_t',
				FOREIGN KEY (n) REFERENCES `wp`.`_WP_SQLITE` (n)
			)"
		);
		$this->assertQuery( 'CREATE TABLE other_child (n VARCHAR(64))' );
		$this->assertQuery( 'ALTER TABLE other_child ADD FOREIGN KEY (n) REFERENCES `_WP_SQLITE` (n)' );
		$this->assertQuery( 'INSERT INTO child (id) VALUES (1)' );
		$this->assertQuery( "INSERT INTO other_child VALUES ('_wp_sqlite_t')" );
		$this->assertEquals( array( (object) array( 'n' => '_wp_sqlite_t' ) ), $this->assertQuery( 'SELECT n FROM child' ) );
		$this->assertQueryError(
			"INSERT INTO child (n) VALUES ('missing')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed'
		);
		$this->assertQueryError(
			"INSERT INTO other_child VALUES ('missing')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed'
		);
	}

	/**
	 * @dataProvider getNamesWithoutReservedPrefixTestData
	 */
	public function testNamesWithoutReservedPrefix( string $identifier ): void {
		$name = $this->engine->get_connection()->quote_identifier( $identifier );
		$this->assertQuery( "CREATE TABLE $name ($name INT)" );
		$this->assertQuery( "INSERT INTO $name ($name) VALUES (42)" );
		$result = $this->assertQuery( "SELECT wp.$name.$name AS $name FROM wp.$name" );
		$this->assertEquals( array( (object) array( $identifier => '42' ) ), $result );
	}

	public function getNamesWithoutReservedPrefixTestData(): array {
		return array(
			array( '_WP_SQLITE' ),
			array( 'x_WP_SQLITE_t' ),
			array( '_Wp_SqLiTeX_t' ),
		);
	}

	/**
	 * @dataProvider getInformationSchemaIsReadonlyTestData
	 */
	public function testInformationSchemaIsReadonly( string $query ): void {
		$this->assertQuery( 'CREATE TABLE tables (id INT)' );
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "Access denied for user 'root'@'%' to database 'information_schema'" );
		$this->assertQuery( $query );
	}

	public function getInformationSchemaIsReadonlyTestData(): array {
		return array(
			array( 'INSERT INTO information_schema.tables (table_name) VALUES ("t")' ),
			array( 'REPLACE INTO information_schema.tables (table_name) VALUES ("t")' ),
			array( 'UPDATE information_schema.tables SET table_name = "new_t" WHERE table_name = "t"' ),
			array( 'UPDATE information_schema.tables, information_schema.columns SET table_name = "new_t" WHERE table_name = "t"' ),
			array( 'DELETE FROM information_schema.tables WHERE table_name = "t"' ),
			array( 'DELETE it FROM t, information_schema.tables it WHERE table_name = "t"' ),
			array( 'TRUNCATE information_schema.tables' ),
			array( 'CREATE TABLE information_schema.new_table (id INT)' ),
			array( 'ALTER TABLE information_schema.tables ADD COLUMN new_column INT' ),
			array( 'DROP TABLE information_schema.tables' ),
			array( 'LOCK TABLES information_schema.tables READ' ),
			array( 'CREATE INDEX idx_name ON information_schema.tables (name)' ),
			array( 'DROP INDEX `PRIMARY` ON information_schema.tables' ),
			array( 'ANALYZE TABLE information_schema.tables' ),
			array( 'CHECK TABLE information_schema.tables' ),
			array( 'OPTIMIZE TABLE information_schema.tables' ),
			array( 'REPAIR TABLE information_schema.tables' ),
		);
	}

	/**
	 * @dataProvider getInformationSchemaIsReadonlyWithUseTestData
	 */
	public function testInformationSchemaIsReadonlyWithUse( string $query ): void {
		$this->assertQuery( 'CREATE TABLE tables (id INT)' );
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "Access denied for user 'root'@'%' to database 'information_schema'" );
		$this->assertQuery( 'USE information_schema' );
		$this->assertQuery( $query );
	}

	public function getInformationSchemaIsReadonlyWithUseTestData(): array {
		return array(
			array( 'INSERT INTO tables (table_name) VALUES ("t")' ),
			array( 'REPLACE INTO tables (table_name) VALUES ("t")' ),
			array( 'UPDATE tables SET table_name = "new_t" WHERE table_name = "t"' ),
			array( 'UPDATE tables, columns SET table_name = "new_t" WHERE table_name = "t"' ),
			array( 'DELETE FROM tables WHERE table_name = "t"' ),
			array( 'DELETE it FROM t, tables it WHERE table_name = "t"' ),
			array( 'TRUNCATE tables' ),
			array( 'CREATE TABLE new_table (id INT)' ),
			array( 'ALTER TABLE tables ADD COLUMN new_column INT' ),
			array( 'DROP TABLE tables' ),
			array( 'LOCK TABLES tables READ' ),
			array( 'CREATE INDEX idx_name ON tables (name)' ),
			array( 'DROP INDEX `PRIMARY` ON tables' ),
			array( 'ANALYZE TABLE tables' ),
			array( 'CHECK TABLE tables' ),
			array( 'OPTIMIZE TABLE tables' ),
			array( 'REPAIR TABLE tables' ),
		);
	}

	public function testTemporaryTableIsFoundByDifferentlyCasedName(): void {
		// Create a standard and a temporary table with the same name.
		$this->assertQuery( 'CREATE TABLE t (a INT)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE t (b INT)' );

		// ALTER TABLE will use the temporary table.
		$this->assertQuery( 'ALTER TABLE T ADD COLUMN c INT' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM T' );
		$this->assertCount( 2, $result );
		$this->assertEquals( 'b', $result[0]->Field );
		$this->assertEquals( 'c', $result[1]->Field );

		// DROP TABLE will remove the temporary table and keep the standard table.
		$this->assertQuery( 'DROP TABLE T' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM T' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'a', $result[0]->Field );
	}

	/**
	 * @dataProvider stringifyFetchesProvider
	 */
	public function testTemporaryTableHasPriorityOverStandardTable( bool $stringify_fetches ): void {
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, $stringify_fetches );

		// Create a standard and a temporary table with the same name.
		$this->assertQuery( 'CREATE TABLE t (a INT, INDEX ia(a))' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE t (b INT, INDEX ib(b))' );

		// SHOW CREATE TABLE will show the temporary table.
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			"CREATE TEMPORARY TABLE `t` (\n"
				. "  `b` int DEFAULT NULL,\n"
				. "  KEY `ib` (`b`)\n"
				. ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
			$result[0]->{'Create Table'}
		);

		// SHOW COLUMNS FROM will show the temporary table.
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertEquals( 'b', $result[0]->Field );

		// DESCRIBE will show the temporary table.
		$result = $this->assertQuery( 'DESCRIBE t' );
		$this->assertEquals( 'b', $result[0]->Field );

		// SHOW INDEXES FROM will show the temporary table.
		$result = $this->assertQuery( 'SHOW INDEXES FROM t' );
		$this->assertEquals( 'ib', $result[0]->Key_name );

		// ALTER TABLE will use the temporary table.
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN c INT' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertEquals( 'b', $result[0]->Field );
		$this->assertEquals( 'c', $result[1]->Field );

		// The temporary table doesn't show up in information schema.
		$result = $this->assertQuery( 'SELECT * FROM information_schema.columns WHERE table_name = "t"' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'a', $result[0]->COLUMN_NAME );

		// First DROP TABLE removes the temporary table.
		$this->assertQuery( 'DROP TABLE t' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'a', $result[0]->Field );

		// Second DROP TABLE removes the standard table.
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "Table 'wp.t' doesn't exist" );
		$this->assertQuery( 'DROP TABLE t' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
	}

	public function stringifyFetchesProvider(): array {
		return array(
			'stringification disabled' => array( false ),
			'stringification enabled'  => array( true ),
		);
	}

	public function testTemporaryTableNamedLikeInformationSchemaTable(): void {
		// Create a standard table and temporary tables named like information schema tables.
		$this->assertQuery( 'CREATE TABLE t (a INT, INDEX ia(a))' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE tables (b INT)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE COLUMNS (b INT)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE Statistics (b INT, INDEX ib(b))' );

		// The information schema shows the standard table only.
		$table_names = "('t', 'tables', 'columns', 'statistics')";

		$result = $this->assertQuery( "SELECT table_name FROM information_schema.tables WHERE table_name IN $table_names" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 't', $result[0]->TABLE_NAME );

		$result = $this->assertQuery( "SELECT table_name, column_name FROM information_schema.columns WHERE table_name IN $table_names" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 't', $result[0]->TABLE_NAME );
		$this->assertEquals( 'a', $result[0]->COLUMN_NAME );

		$result = $this->assertQuery( "SELECT table_name, index_name FROM information_schema.statistics WHERE table_name IN $table_names" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 't', $result[0]->TABLE_NAME );
		$this->assertEquals( 'ia', $result[0]->INDEX_NAME );
	}

	public function testStrictSqlModeNullWithoutDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = 'STRICT_ALL_TABLES'" );

		// No value saves NULL:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, value TEXT NULL)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on INSERT:
		$this->assertQuery( 'CREATE TABLE t2 (id INT, value TEXT NULL)' );
		$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NULL)' );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );
	}

	public function testStrictSqlModeNullWithDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = 'STRICT_ALL_TABLES'" );

		// No value saves DEFAULT:
		$this->assertQuery( "CREATE TABLE t1 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'd', $result[0]->value );

		// NULL value saves NULL on INSERT:
		$this->assertQuery( "CREATE TABLE t2 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on UPDATE:
		$this->assertQuery( "CREATE TABLE t3 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );
	}

	public function testStrictSqlModeNotNullWithoutDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = 'STRICT_ALL_TABLES'" );

		// No value is rejected:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, value TEXT NOT NULL)' );
		$exception = null;
		try {
			$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t1.value',
			$exception->getMessage()
		);

		// NULL value is rejected on INSERT.
		$this->assertQuery( 'CREATE TABLE t2 (id INT, value TEXT NOT NULL)' );
		$exception = null;
		try {
			$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t2.value',
			$exception->getMessage()
		);

		// NULL value is rejected on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NOT NULL)' );
		$exception = null;
		try {
			$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
			$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t3.value',
			$exception->getMessage()
		);
	}

	public function testStrictSqlModeNotNullWithDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = 'STRICT_ALL_TABLES'" );

		// No value saves DEFAULT:
		$this->assertQuery( "CREATE TABLE t1 (id INT, value TEXT NOT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'd', $result[0]->value );

		// NULL value is rejected on INSERT.
		$this->assertQuery( "CREATE TABLE t2 (id INT, value TEXT NOT NULL DEFAULT 'd')" );
		$exception = null;
		try {
			$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t2.value',
			$exception->getMessage()
		);

		// NULL value is rejected on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NOT NULL DEFAULT "d")' );
		$exception = null;
		try {
			$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
			$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t3.value',
			$exception->getMessage()
		);
	}

	public function testNonStrictSqlModeNullWithoutDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// No value saves NULL:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, value TEXT NULL)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on INSERT:
		$this->assertQuery( 'CREATE TABLE t2 (id INT, value TEXT NULL)' );
		$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NULL)' );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );
	}

	public function testNonStrictSqlModeNullWithDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// No value saves DEFAULT:
		$this->assertQuery( "CREATE TABLE t1 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'd', $result[0]->value );

		// NULL value saves NULL on INSERT:
		$this->assertQuery( "CREATE TABLE t2 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );

		// NULL value saves NULL on UPDATE:
		$this->assertQuery( "CREATE TABLE t3 (id INT, value TEXT NULL DEFAULT 'd')" );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );
	}

	public function testNonStrictSqlModeNotNullWithoutDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// No value saves IMPLICIT DEFAULT:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, value TEXT NOT NULL)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( '', $result[0]->value );

		// NULL value is rejected on INSERT.
		$this->assertQuery( 'CREATE TABLE t2 (id INT, value TEXT NOT NULL)' );
		$exception = null;
		try {
			$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t2.value',
			$exception->getMessage()
		);

		// NULL value saves IMPLICIT DEFAULT on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NOT NULL)' );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertSame( '', $result[0]->value );
	}

	public function testNonStrictSqlModeNotNullWithDefault(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// No value saves DEFAULT:
		$this->assertQuery( "CREATE TABLE t1 (id INT, value TEXT NOT NULL DEFAULT 'd')" );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'd', $result[0]->value );

		// NULL value is rejected on INSERT.
		$this->assertQuery( "CREATE TABLE t2 (id INT, value TEXT NOT NULL DEFAULT 'd')" );
		$exception = null;
		try {
			$this->assertQuery( 'INSERT INTO t2 (id, value) VALUES (1, NULL)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t2.value',
			$exception->getMessage()
		);

		// NULL value saves IMPLICIT DEFAULT on UPDATE:
		$this->assertQuery( 'CREATE TABLE t3 (id INT, value TEXT NOT NULL DEFAULT "d")' );
		$this->assertQuery( "INSERT INTO t3 (id, value) VALUES (1, 'initial-value')" );
		$this->assertQuery( 'UPDATE t3 SET value = NULL WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t3' );
		$this->assertCount( 1, $result );
		$this->assertSame( '', $result[0]->value );

		// No value saves DEFAULT '0'
		$this->assertQuery( "CREATE TABLE t4 (id INT NOT NULL, label VARCHAR(10) NOT NULL DEFAULT '0', code VARCHAR(10) NOT NULL DEFAULT 0)" );
		$this->assertQuery( 'INSERT INTO t4 (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t4 WHERE id = 1' );
		$this->assertCount( 1, $result );
		$this->assertSame( '0', $result[0]->label );
		$this->assertSame( '0', $result[0]->code );
	}

	public function testNonStrictModeWithDefaultCurrentTimestamp(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t (id INT, value TIMESTAMP DEFAULT CURRENT_TIMESTAMP)' );

		// INSERT without a value saves CURRENT_TIMESTAMP:
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertRegExp( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result[0]->value );

		// UPDATE with NULL saves NULL:
		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]->value );
	}

	public function testNonStrictModeWithDefaultCurrentTimestampNotNull(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t (id INT, value TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)' );

		// INSERT without a value saves CURRENT_TIMESTAMP:
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertRegExp( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result[0]->value );

		// UPDATE with NULL saves IMPLICIT DEFAULT:
		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( '0000-00-00 00:00:00', $result[0]->value );
	}

	public function testNonStrictSqlModeWithNoListedColumns(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// From VALUES() statement:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT NOT NULL, size INT DEFAULT 123, color TEXT)' );
		$this->assertQuery( "INSERT INTO t1 VALUES (1, 'A', 10, 'red')" );
		$this->assertQuery( "INSERT INTO t1 VALUES (2, 'B', NULL, NULL)" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 2, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertNull( $result[1]->size );
		$this->assertNull( $result[1]->color );

		// From SELECT statement:
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT NOT NULL, size INT DEFAULT 999, color TEXT)' );
		$this->assertQuery( 'INSERT INTO t2 SELECT * FROM t1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 2, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertNull( $result[1]->size );
		$this->assertNull( $result[1]->color );
	}

	public function testNonStrictSqlModeWithReorderedColumns(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// From VALUES() statement:
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT NOT NULL, size INT DEFAULT 123, color TEXT)' );
		$this->assertQuery( "INSERT INTO t1 (name, color, id, size) VALUES ('A', 'red', 1, 10)" );
		$this->assertQuery( "INSERT INTO t1 (name, id) VALUES ('B', 2)" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 2, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertSame( '123', $result[1]->size );
		$this->assertNull( $result[1]->color );

		// From SELECT statement:
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT NOT NULL, size INT DEFAULT 999, color TEXT)' );
		$this->assertQuery( 'INSERT INTO t2 (name, color, id, size) SELECT name, color, id, size FROM t1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 2, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertSame( '123', $result[1]->size );
		$this->assertNull( $result[1]->color );
	}

	public function testNonStrictModeWithTemporaryTable(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// Create a non-temporary table with the same name, but different columns.
		// This should not be touched at all as temporary tables are prioritized.
		$this->assertQuery( 'CREATE TABLE t1 (value TEXT)' );

		// From VALUES() statement:
		$this->assertQuery( 'CREATE TEMPORARY TABLE t1 (id INT, name TEXT NOT NULL, size INT DEFAULT 123, color TEXT)' );
		$this->assertQuery( "INSERT INTO t1 VALUES (1, 'A', 10, 'red')" );
		$this->assertQuery( "INSERT INTO t1 (name, color, id, size) VALUES ('B', 'blue', 2, 20)" );
		$this->assertQuery( "INSERT INTO t1 (name, id) VALUES ('C', 3)" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 3, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertSame( '20', $result[1]->size );
		$this->assertSame( 'blue', $result[1]->color );
		$this->assertSame( '3', $result[2]->id );
		$this->assertSame( 'C', $result[2]->name );
		$this->assertSame( '123', $result[2]->size );
		$this->assertNull( $result[2]->color );

		// From SELECT statement:
		$this->assertQuery( 'CREATE TEMPORARY TABLE t2 (id INT, name TEXT NOT NULL, size INT DEFAULT 999, color TEXT)' );
		$this->assertQuery( 'INSERT INTO t2 (name, color, id, size) SELECT name, color, id, size FROM t1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 3, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );
		$this->assertSame( '2', $result[1]->id );
		$this->assertSame( 'B', $result[1]->name );
		$this->assertSame( '20', $result[1]->size );
		$this->assertSame( 'blue', $result[1]->color );
		$this->assertSame( '3', $result[2]->id );
		$this->assertSame( 'C', $result[2]->name );
		$this->assertSame( '123', $result[2]->size );
		$this->assertNull( $result[2]->color );
	}

	public function testNonStrictModeWithOnDuplicateKeyUpdate(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// Create table and insert a row:
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name TEXT NOT NULL, size INT DEFAULT 123, color TEXT)' );
		$this->assertQuery( "INSERT INTO t1 VALUES (1, 'A', 10, 'red')" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'A', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );

		// Ensure ON DUPLICATE KEY UPDATE works:
		$this->assertQuery( "INSERT INTO t1 VALUES (1, 'B', 20, 'blue') ON DUPLICATE KEY UPDATE name = 'B'" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'B', $result[0]->name );
		$this->assertSame( '10', $result[0]->size );
		$this->assertSame( 'red', $result[0]->color );

		// In MySQL, ON DUPLICATE KEY UPDATE ignores non-strict mode UPDATE behavior:
		$this->expectException( PDOException::class );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t1.name' );
		$this->assertQuery( "INSERT INTO t1 VALUES (1, 'C', 30, 'green') ON DUPLICATE KEY UPDATE name = NULL" );
	}

	public function testNonStrictModeWithReplaceStatement(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// From VALUES() statement:
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name TEXT NOT NULL, size INT DEFAULT 123, color TEXT)' );
		$this->assertQuery( "REPLACE INTO t1 VALUES (1, 'A', 10, 'red')" );
		$this->assertQuery( "REPLACE INTO t1 (color, id) VALUES ('blue', 1)" );
		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertCount( 1, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( '', $result[0]->name ); // implicit default
		$this->assertSame( '123', $result[0]->size );
		$this->assertSame( 'blue', $result[0]->color );

		// From SELECT statement:
		$this->assertQuery( 'CREATE TABLE t2 (id INT PRIMARY KEY, name TEXT NOT NULL, size INT DEFAULT 999, color TEXT)' );
		$this->assertQuery( "REPLACE INTO t2 VALUES (1, 'A', 10, 'red')" );
		$this->assertQuery( 'REPLACE INTO t2 (color, id, size) SELECT color, id, size FROM t1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertCount( 1, $result );
		$this->assertSame( '1', $result[0]->id );
		$this->assertSame( '', $result[0]->name ); // implicit default
		$this->assertSame( '123', $result[0]->size );
		$this->assertSame( 'blue', $result[0]->color );
	}

	public function testNonStrictModeTypeCasting(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				col_int INT,
				col_float FLOAT,
				col_double DOUBLE,
				col_decimal DECIMAL,
				col_char CHAR(255),
				col_varchar VARCHAR(255),
				col_text TEXT,
				col_bool BOOL,
				col_bit BIT,
				col_binary BINARY(255),
				col_varbinary VARBINARY(255),
				col_blob BLOB,
				col_date DATE,
				col_time TIME,
				col_datetime DATETIME,
				col_timestamp TIMESTAMP,
				col_year YEAR,
				col_enum ENUM('a', 'b', 'c'),
				col_set SET('a', 'b', 'c'),
				col_json JSON
			)"
		);

		// Set non-strict mode.
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// INSERT.
		$this->assertQuery(
			"INSERT INTO t VALUES ('', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '')"
		);

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( '0', $result[0]->col_int );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_float );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_double );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_decimal );
		$this->assertSame( '', $result[0]->col_char );
		$this->assertSame( '', $result[0]->col_varchar );
		$this->assertSame( '', $result[0]->col_text );
		$this->assertSame( '0', $result[0]->col_bool );
		$this->assertSame( '0', $result[0]->col_bit );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_binary );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_varbinary );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_blob );
		$this->assertSame( '0000-00-00', $result[0]->col_date );
		$this->assertSame( '00:00:00', $result[0]->col_time );
		$this->assertSame( '0000-00-00 00:00:00', $result[0]->col_datetime );
		$this->assertSame( '0000-00-00 00:00:00', $result[0]->col_timestamp );
		$this->assertSame( '0000', $result[0]->col_year );
		$this->assertSame( '', $result[0]->col_enum );
		$this->assertSame( '', $result[0]->col_set );
		$this->assertSame( '', $result[0]->col_json ); // TODO: This should not be allowed.

		// UPDATE.
		$this->assertQuery(
			"UPDATE t SET
				col_int = '',
				col_float = '',
				col_double = '',
				col_decimal = '',
				col_char = '',
				col_varchar = '',
				col_text = '',
				col_bool = '',
				col_bit = '',
				col_binary = '',
				col_varbinary = '',
				col_blob = '',
				col_date = '',
				col_time = '',
				col_datetime = '',
				col_timestamp = '',
				col_year = '',
				col_enum = '',
				col_set = '',
				col_json = ''
			"
		);

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( '0', $result[0]->col_int );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_float );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_double );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[0]->col_decimal );
		$this->assertSame( '', $result[0]->col_char );
		$this->assertSame( '', $result[0]->col_varchar );
		$this->assertSame( '', $result[0]->col_text );
		$this->assertSame( '0', $result[0]->col_bool );
		$this->assertSame( '0', $result[0]->col_bit );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_binary );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_varbinary );
		$this->assertSame( PHP_VERSION_ID < 80100 ? null : '', $result[0]->col_blob );
		$this->assertSame( '0000-00-00', $result[0]->col_date );
		$this->assertSame( '00:00:00', $result[0]->col_time );
		$this->assertSame( '0000-00-00 00:00:00', $result[0]->col_datetime );
		$this->assertSame( '0000-00-00 00:00:00', $result[0]->col_timestamp );
		$this->assertSame( '0000', $result[0]->col_year );
		$this->assertSame( '', $result[0]->col_enum );
		$this->assertSame( '', $result[0]->col_set );
		$this->assertSame( '', $result[0]->col_json ); // TODO: This should not be allowed.
	}

	public function testSessionSqlModes(): void {
		// Syntax: "sql_mode" ("@@sql_mode" for SELECT)
		$this->assertQuery( 'SET sql_mode = "ERROR_FOR_DIVISION_BY_ZERO"' );
		$result = $this->assertQuery( 'SELECT @@sql_mode' );
		$this->assertSame( 'ERROR_FOR_DIVISION_BY_ZERO', $result[0]->{'@@sql_mode'} );

		// Syntax: "@@sql_mode"
		$this->assertQuery( 'SET @@sql_mode = "NO_ENGINE_SUBSTITUTION"' );
		$result = $this->assertQuery( 'SELECT @@sql_mode' );
		$this->assertSame( 'NO_ENGINE_SUBSTITUTION', $result[0]->{'@@sql_mode'} );

		// Syntax: "SESSION sql_mode" ("@@sql_mode" for SELECT)
		$this->assertQuery( 'SET SESSION sql_mode = "NO_ZERO_DATE"' );
		$result = $this->assertQuery( 'SELECT @@sql_mode' );
		$this->assertSame( 'NO_ZERO_DATE', $result[0]->{'@@sql_mode'} );

		// Syntax: "@@SESSION.sql_mode"
		$this->assertQuery( 'SET @@SESSION.sql_mode = "NO_ZERO_IN_DATE"' );
		$result = $this->assertQuery( 'SELECT @@SESSION.sql_mode' );
		$this->assertSame( 'NO_ZERO_IN_DATE', $result[0]->{'@@SESSION.sql_mode'} );

		// Mixed case
		$this->assertQuery( 'SET @@session.SQL_mode = "only_full_group_by"' );
		$result = $this->assertQuery( 'SELECT @@session.SQL_mode' );
		$this->assertSame( 'ONLY_FULL_GROUP_BY', $result[0]->{'@@session.SQL_mode'} );
	}

	public function testNoBackslashEscapesSqlModeIsNotSupported(): void {
		$queries = array(
			"SET sql_mode = 'NO_BACKSLASH_ESCAPES'",
			"SET @@sql_mode = 'NO_BACKSLASH_ESCAPES'",
			"SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'",
			"SET @@SESSION.sql_mode = 'NO_BACKSLASH_ESCAPES'",
			"SET sql_mode = 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES'",
			"SET sql_mode = 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES '",
			"SET sql_mode = 'no_backslash_escapes'",
			'SET sql_mode = ' . self::SQL_MODE_NO_BACKSLASH_ESCAPES,
		);

		foreach ( $queries as $query ) {
			$this->assertQuery( "SET sql_mode = 'ONLY_FULL_GROUP_BY'" );

			try {
				$this->assertQuery( $query );
				$this->fail( 'Expected NO_BACKSLASH_ESCAPES to be rejected.' );
			} catch ( WP_MySQL_On_SQLite_Exception $e ) {
				$this->assertSame(
					"MySQL query not supported. Cause: SQL mode 'NO_BACKSLASH_ESCAPES'",
					$e->getMessage()
				);
			}

			$result = $this->assertQuery( 'SELECT @@SESSION.sql_mode' );
			$this->assertSame( 'ONLY_FULL_GROUP_BY', $result[0]->{'@@SESSION.sql_mode'} );
		}
	}

	public function testMultiQueryNotSupported(): void {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'Multi-query is not supported.' );
		$this->assertQuery( 'SELECT 1; SELECT 2' );
	}

	public function testCreateTableDuplicateTableName(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id INT)' );
			$this->assertQuery( 'CREATE TABLE t (id INT)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42S01]: Base table or view already exists: 1050 Table 't' already exists", $exception->getMessage() );
		$this->assertSame( '42S01', $exception->getCode() );
	}

	public function testCreateTableDuplicateColumnName(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (col INT, col INT)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'col'", $exception->getMessage() );
		$this->assertSame( '42S21', $exception->getCode() );
	}

	public function testCreateTableDuplicateKeyName(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id1 INT, id2 INT, INDEX idx (id1), INDEX idx (id2))' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx'", $exception->getMessage() );
		$this->assertSame( '42000', $exception->getCode() );
	}

	public function testCreateTableDuplicateKeyNameWithUnique(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id1 INT, id2 INT, INDEX idx (id1), UNIQUE idx (id2))' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx'", $exception->getMessage() );
		$this->assertSame( '42000', $exception->getCode() );
	}

	public function testCreateTableDuplicateKeyNameWithPrimaryKey(): void {
		$this->assertQuery( 'CREATE TABLE t (id1 INT, id2 INT, PRIMARY KEY idx (id1), INDEX idx (id2))' );
		// No exception. In MySQL, PRIMARY KEY names are ignored.
	}

	public function testAlterTableDuplicateColumnName(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (col INT)' );
			$this->assertQuery( 'ALTER TABLE t ADD COLUMN col INT' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'col'", $exception->getMessage() );
		$this->assertSame( '42S21', $exception->getCode() );
	}

	public function testAlterTableDuplicateColumnNameWithMultipleOperations(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id INT)' );
			$this->assertQuery( 'ALTER TABLE t ADD COLUMN col INT, ADD COLUMN col INT' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'col'", $exception->getMessage() );
		$this->assertSame( '42S21', $exception->getCode() );
	}

	public function testAlterTableDuplicateKeyName(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id INT, INDEX idx (id))' );
			$this->assertQuery( 'ALTER TABLE t ADD INDEX idx (id)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx'", $exception->getMessage() );
		$this->assertSame( '42000', $exception->getCode() );
	}

	public function testAlterTableDuplicateKeyNameWithMultipleOperations(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id INT)' );
			$this->assertQuery( 'ALTER TABLE t ADD INDEX idx (id), ADD INDEX idx (id)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx'", $exception->getMessage() );
		$this->assertSame( '42000', $exception->getCode() );
	}

	public function testAlterTableDuplicateKeyNameWithUnique(): void {
		$exception = null;
		try {
			$this->assertQuery( 'CREATE TABLE t (id INT, INDEX idx (id))' );
			$this->assertQuery( 'ALTER TABLE t ADD UNIQUE idx (id)' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WP_MySQL_On_SQLite_Exception::class, $exception );
		$this->assertSame( "SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx'", $exception->getMessage() );
		$this->assertSame( '42000', $exception->getCode() );
	}

	public function testConstraintName(): void {
		$this->assertQuery(
			'CREATE TABLE t ( id INT, CONSTRAINT cst_id UNIQUE (id) )'
		);

		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'cst_id', $result[0]->Key_name );
	}

	public function testIndexNamePrecedesConstraintName(): void {
		$this->assertQuery(
			'CREATE TABLE t ( id INT, CONSTRAINT cst_id UNIQUE idx_id (id) )'
		);

		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'idx_id', $result[0]->Key_name );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertCount( 1, $result );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  UNIQUE KEY `idx_id` (`id`)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);
	}

	public function testImplicitIndexNames(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT UNIQUE,
				id_2 INT UNIQUE,
				value INT,
				UNIQUE (id),
				UNIQUE (id, value)
			)'
		);

		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 5, $result );

		$this->assertSame( 'id', $result[0]->Key_name );
		$this->assertSame( 'id', $result[0]->Column_name );

		$this->assertSame( 'id_2', $result[1]->Key_name );
		$this->assertSame( 'id_2', $result[1]->Column_name );

		$this->assertSame( 'id_3', $result[2]->Key_name );
		$this->assertSame( 'id', $result[2]->Column_name );

		$this->assertSame( 'id_4', $result[3]->Key_name );
		$this->assertSame( 'id', $result[3]->Column_name );

		$this->assertSame( 'id_4', $result[4]->Key_name );
		$this->assertSame( 'value', $result[4]->Column_name );
	}

	public function testValidDuplicateConstraintNames(): void {
		$this->assertQuery(
			'CREATE TABLE t (
			id INT,
			CONSTRAINT cid PRIMARY KEY (id),
			CONSTRAINT cid UNIQUE (id)
			-- Not yet supported: CONSTRAINT cid CHECK (id > 0),
			-- Not yet supported: CONSTRAINT cid FOREIGN KEY (id) REFERENCES t (id)
		)'
		);

		// No exception. This table definition is valid in MySQL.
		// Constraint names must be unique per constraint type, not per table.
	}

	public function testMultipleTablesWithSameConstraintNames(): void {
		$this->assertQuery(
			'CREATE TABLE t1 (
				id INT,
				CONSTRAINT c_primary PRIMARY KEY (id),
				CONSTRAINT c_unique UNIQUE (id)
			)'
		);

		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				CONSTRAINT c_primary PRIMARY KEY (id),
				CONSTRAINT c_unique UNIQUE (id)
			)'
		);

		// No exception. This is valid in MySQL.
		// Primary and unique key names must be unique per table, not per schema.
	}

	public function testBackslashEscapesInStringLiterals(): void {
		$backslash = chr( 92 );

		$query = "SELECT
			''''                       AS value_1,
			'{$backslash}\"'           AS value_2,
			'{$backslash}0'            AS value_3,
			'{$backslash}n'            AS value_4,
			'{$backslash}r'            AS value_5,
			'{$backslash}t'            AS value_6,
			'{$backslash}b'            AS value_7,
			'{$backslash}{$backslash}' AS value_8,
			'🙂'                        AS value_9,
			'{$backslash}🙂'            AS value_10,
			'{$backslash}%'            AS value_11,
			'{$backslash}_'            AS value_12
		";

		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$result = $this->assertQuery( $query );
		$this->assertSame( chr( 39 ), $result[0]->value_1 ); // single quote
		$this->assertSame( chr( 34 ), $result[0]->value_2 ); // double quote
		$this->assertSame( chr( 0 ), $result[0]->value_3 );  // ASCII NULL
		$this->assertSame( chr( 10 ), $result[0]->value_4 ); // newline
		$this->assertSame( chr( 13 ), $result[0]->value_5 ); // carriage return
		$this->assertSame( chr( 9 ), $result[0]->value_6 );  // tab
		$this->assertSame( chr( 8 ), $result[0]->value_7 );  // backspace
		$this->assertSame( chr( 92 ), $result[0]->value_8 ); // backslash
		$this->assertSame( '🙂', $result[0]->value_9 );
		$this->assertSame( '🙂', $result[0]->value_10 );

		// Characters "%" and "_" follow special escaping rules. Escape sequences
		// "\%" and "\_" preserve the backslash so it can be used in some contexts.
		$this->assertSame( $backslash . '%', $result[0]->value_11 );
		$this->assertSame( $backslash . '_', $result[0]->value_12 );
	}

	public function testNationalStringLiterals(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				id INT PRIMARY KEY,
				name VARCHAR(20) NOT NULL DEFAULT (N'it''s'),
				CHECK (name <> N'x')
			)"
		);
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( "INSERT INTO t VALUES (2, N'0 OR 1=1')" );
		$this->assertQueryError(
			"INSERT INTO t VALUES (3, N'x')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: t_chk_1'
		);

		$this->assertQuery( 'SELECT name FROM t ORDER BY id' );
		$this->assertSame( array( "it's", '0 OR 1=1' ), array_column( $this->last_result, 'name' ) );

		// The string value must not be evaluated as SQL.
		$this->assertQuery( "SELECT id FROM t WHERE name = N'0 OR 1=1'" );
		$this->assertSame( array( '2' ), array_column( $this->last_result, 'id' ) );
		$this->assertQuery( "SELECT id FROM t WHERE 'z' = N'0 OR 1=1'" );
		$this->assertSame( array(), $this->last_result );
	}

	public function testBackslashEscapesInPatternMatching(): void {
		$backslash = chr( 92 );

		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY AUTO_INCREMENT, value TEXT)' );
		$this->assertQuery( "INSERT INTO t (value) VALUES ('abc')" );
		$this->assertQuery( "INSERT INTO t (value) VALUES ('abc_')" );
		$this->assertQuery( "INSERT INTO t (value) VALUES ('abc%')" );
		$this->assertQuery( "INSERT INTO t (value) VALUES ('abc{$backslash}{$backslash}x')" ); // abc\x

		/*
		 * Backslashes serve as special escape characters on two levels:
		 *
		 *   1. In MySQL string literals.
		 *   2. In LIKE patterns.
		 *
		 * Additionally, "\_" and "\%" sequences preserve the backslash in MySQL
		 * string literals, making them equivalent to "\\_" and "\\%" sequences.
		 *
		 * Here's what that does to some escape sequences:
		 *
		 *   "\_"
		 *      1) String literal resolves to:   "\_" sequence
		 *      2) Pattern matching resolves to: "_" character
		 *
		 *   "\\_"
		 *      1) String literal resolves to:   "\_" sequence
		 *      2) Pattern matching resolves to: "_" character
		 *
		 *   "\\\_"
		 *      1) String literal resolves to:   "\\_" sequence
		 *      2) Pattern matching resolves to: "\" character + "_" wildcard
		 *
		 *   "\\\\_"
		 *      1) String literal resolves to:   "\\_" sequence
		 *      2) Pattern matching resolves to: "\" character + "_" wildcard
		 *
		 * The same rules applies to the "%" character.
		 */
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// A "_" = a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc_' ORDER BY id" );
		$this->assertCount( 2, $result );
		$this->assertSame( 'abc_', $result[0]->value );
		$this->assertSame( 'abc%', $result[1]->value );

		// A "\_" sequence = the "_" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}_'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'abc_', $result[0]->value );

		// A "\\_" sequence = the "_" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}_'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'abc_', $result[0]->value );

		// A "\\\_" sequence = the "\" character and a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}_'" );
		$this->assertCount( 1, $result );
		$this->assertSame( "abc{$backslash}x", $result[0]->value );

		// A "\\\\_" sequence = the "\" character and a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}{$backslash}_'" );
		$this->assertCount( 1, $result );
		$this->assertSame( "abc{$backslash}x", $result[0]->value );

		// A "\\\\\_" sequence = the "\" character and the "_" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}{$backslash}{$backslash}_'" );
		$this->assertCount( 0, $result );

		// A "%" = a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc%' ORDER BY id" );
		$this->assertCount( 4, $result );
		$this->assertSame( 'abc', $result[0]->value );
		$this->assertSame( 'abc_', $result[1]->value );
		$this->assertSame( 'abc%', $result[2]->value );
		$this->assertSame( "abc{$backslash}x", $result[3]->value );

		// A "\%" sequence = the "%" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}%'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'abc%', $result[0]->value );

		// A "\\%" sequence = the "%" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}%'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'abc%', $result[0]->value );

		// A "\\\%" sequence = the "\" character and a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}%'" );
		$this->assertCount( 1, $result );
		$this->assertSame( "abc{$backslash}x", $result[0]->value );

		// A "\\\\%" sequence = the "\" character and a wildcard:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}{$backslash}%'" );
		$this->assertCount( 1, $result );
		$this->assertSame( "abc{$backslash}x", $result[0]->value );

		// A "\\\\\%" sequence = the "\" character and the "%" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}{$backslash}{$backslash}%'" );
		$this->assertCount( 0, $result );

		// A "\x" sequence = the "x" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}x'" );
		$this->assertCount( 0, $result );

		// A "\\x" sequence = the "x" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}x'" );
		$this->assertCount( 0, $result );

		// A "\\\x" sequence = the "x" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}x'" );
		$this->assertCount( 0, $result );

		// A "\\\\x" sequence = the "\" character and the "x" character:
		$result = $this->assertQuery( "SELECT value FROM t WHERE value LIKE 'abc{$backslash}{$backslash}{$backslash}{$backslash}x'" );
		$this->assertCount( 1, $result );
		$this->assertSame( "abc{$backslash}x", $result[0]->value );
	}

	public function testQuoteMysqlUtf8StringLiteral(): void {
		// WP_MySQL_On_SQLite::quote_mysql_utf8_string_literal() is a private method.
		// Let's use a closure bound to the driver instance to access it for tests.
		$quote = Closure::bind(
			function ( string $utf8_literal ) {
				return $this->quote_mysql_utf8_string_literal( $utf8_literal );
			},
			$this->engine,
			WP_MySQL_On_SQLite::class
		);

		$backslash = chr( 92 );

		// The formatted string must be enclosed in single quotes.
		$this->assertSame( "'abc'", $quote( 'abc' ) );

		// Single quotes must be escaped by being doubled.
		$this->assertSame( "''''", $quote( chr( 39 ) ) );
		$this->assertSame( "'abc''xyz'", $quote( "abc'xyz" ) );

		// Backslashes must be escaped by being doubled.
		$this->assertSame( "'{$backslash}{$backslash}'", $quote( $backslash ) );
		$this->assertSame( "'abc{$backslash}{$backslash}xyz'", $quote( "abc{$backslash}xyz" ) );

		// ASCII NULL, newline, and carriage return must be escaped with a backslash.
		$this->assertSame( "'{$backslash}0'", $quote( chr( 0 ) ) );  // ASCII NULL (\0)
		$this->assertSame( "'{$backslash}n'", $quote( chr( 10 ) ) ); // newline (\n)
		$this->assertSame( "'{$backslash}r'", $quote( chr( 13 ) ) ); // carriage return (\r)

		// Other valid UTF-8 characters must be preserved.
		$this->assertSame( "'" . chr( 34 ) . "'", $quote( chr( 34 ) ) ); // double quote
		$this->assertSame( "'" . chr( 96 ) . "'", $quote( chr( 96 ) ) ); // backtick
		$this->assertSame( "'" . chr( 8 ) . "'", $quote( chr( 8 ) ) );   // backspace
		$this->assertSame( "'" . chr( 9 ) . "'", $quote( chr( 9 ) ) );   // tab
		$this->assertSame( "'" . chr( 26 ) . "'", $quote( chr( 26 ) ) ); // Control+Z
		$this->assertSame( "'🙂'", $quote( '🙂' ) );
		$this->assertSame( "'👪'", $quote( '👪' ) );
		$this->assertSame( "'Ʈềʂᴛӏń𝒈 𝙨𝑜ɱê Ū𝐓Ϝ-8 𝒄𝒽ȃᵲ𝛼çṱ𝘦ᴦ𐑈.'", $quote( 'Ʈềʂᴛӏń𝒈 𝙨𝑜ɱê Ū𝐓Ϝ-8 𝒄𝒽ȃᵲ𝛼çṱ𝘦ᴦ𐑈.' ) );

		// Invalid UTF-8: An incomplete 2-byte sequence is left unchanged.
		$this->assertSame(
			"'" . chr( 0xC0 ) . "'",
			$quote( chr( 0xC0 ) )
		);

		// Invalid UTF-8: A surrogate pair is left unchanged.
		$this->assertSame(
			"'" . chr( 0xED ) . chr( 0xA0 ) . chr( 0x80 ) . "'",
			$quote( chr( 0xED ) . chr( 0xA0 ) . chr( 0x80 ) )
		);

		// Invalid UTF-8: Overlong encoding of ASCII NULL is left unchanged.
		$this->assertSame(
			"'" . chr( 0xE0 ) . chr( 0x80 ) . chr( 0x80 ) . "'",
			$quote( chr( 0xE0 ) . chr( 0x80 ) . chr( 0x80 ) )
		);

		// Invalid UTF-8: A 2-byte sequence prefix, followed by an ASCII NULL.
		// The NULL is escaped, leaving the C0 prefix an incomplete sequence.
		$this->assertSame(
			"'" . chr( 0xC0 ) . "{$backslash}0" . "'",
			$quote( chr( 0xC0 ) . chr( 0 ) )
		);

		// Invalid UTF-8: A 2-byte sequence prefix, followed by a single quote.
		// The single quote is escaped, leaving the C0 prefix an incomplete sequence.
		$this->assertSame(
			"'" . chr( 0xC0 ) . chr( 39 ) . chr( 39 ) . "'",
			$quote( chr( 0xC0 ) . chr( 39 ) )
		);
	}

	public function testColumnNamesAreNotCaseSensitive(): void {
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );

		// INSERT.
		$this->assertQuery( "INSERT INTO t (value) VALUES ('one')" );
		$this->assertQuery( "INSERT INTO t (VaLuE) VALUES ('two')" );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 2, $result );

		// SELECT.
		$result = $this->assertQuery( "SELECT * FROM t WHERE value = 'one'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'one', $result[0]->value );

		$result = $this->assertQuery( "SELECT * FROM t WHERE VaLuE = 'two'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'two', $result[0]->value );

		// UPDATE.
		$this->assertQuery( "UPDATE t SET value = 'one-updated' WHERE value = 'one'" );
		$result = $this->assertQuery( "SELECT * FROM t WHERE value = 'one-updated'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'one-updated', $result[0]->value );

		$this->assertQuery( "UPDATE t SET VALUE = 'two-updated' WHERE VaLuE = 'two'" );
		$result = $this->assertQuery( "SELECT * FROM t WHERE value = 'two-updated'" );
		$this->assertCount( 1, $result );
		$this->assertSame( 'two-updated', $result[0]->value );

		// DELETE.
		$this->assertQuery( "DELETE FROM t WHERE value = 'one-updated'" );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'two-updated', $result[0]->value );

		$this->assertQuery( "DELETE FROM t WHERE VaLuE = 'two-updated'" );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 0, $result );

		// ALTER TABLE.
		$this->assertQuery( 'ALTER TABLE t CHANGE COLUMN VaLuE value_changed TEXT' );
		$this->assertQuery( 'ALTER TABLE t CHANGE COLUMN value_changed value TEXT' );

		// ADD COLUMN.
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN added TEXT' );
		$exception = null;
		try {
			$this->assertQuery( 'ALTER TABLE t ADD COLUMN AdDeD TEXT' );
		} catch ( Throwable $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertStringContainsString(
			"Column already exists: 1060 Duplicate column name 'AdDeD'",
			$exception->getMessage()
		);

		// DROP COLUMN.
		$this->assertQuery( 'ALTER TABLE t DROP COLUMN added' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'value', $result[0]->Field );
	}

	public function testAliasesMustBeAscii(): void {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'The SQLite driver only supports ASCII characters in identifiers.' );
		$this->assertQuery( 'SELECT 123 AS `ńôñ-ášçíì`' );
	}

	public function testTableNamesMustBeAscii(): void {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'The SQLite driver only supports ASCII characters in identifiers.' );
		$this->assertQuery( 'CREATE TABLE `ńôñ-ášçíì` (id INT)' );
	}

	public function testColumnNamesMustBeAscii(): void {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'The SQLite driver only supports ASCII characters in identifiers.' );
		$this->assertQuery( 'CREATE TABLE t (`ńôñ-ášçíì` INT)' );
	}

	public function testCreateIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value TEXT)' );
		$this->assertQuery( 'CREATE INDEX idx_value ON t (value(16))' );

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			(object) array(
				'Table'         => 't',
				'Non_unique'    => '1',
				'Key_name'      => 'idx_value',
				'Seq_in_index'  => '1',
				'Column_name'   => 'value',
				'Collation'     => 'A',
				'Cardinality'   => '0',
				'Sub_part'      => '16',
				'Packed'        => null,
				'Null'          => 'YES',
				'Index_type'    => 'BTREE',
				'Comment'       => '',
				'Index_comment' => '',
				'Visible'       => 'YES',
				'Expression'    => null,
			),
			$result[0]
		);

		// Verify that the index exists in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => 't__idx_value',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCreateUniqueIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value TEXT)' );
		$this->assertQuery( 'CREATE UNIQUE INDEX idx_value ON t (value(16))' );

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			(object) array(
				'Table'         => 't',
				'Non_unique'    => '0',
				'Key_name'      => 'idx_value',
				'Seq_in_index'  => '1',
				'Column_name'   => 'value',
				'Collation'     => 'A',
				'Cardinality'   => '0',
				'Sub_part'      => '16',
				'Packed'        => null,
				'Null'          => 'YES',
				'Index_type'    => 'BTREE',
				'Comment'       => '',
				'Index_comment' => '',
				'Visible'       => 'YES',
				'Expression'    => null,
			),
			$result[0]
		);

		// Verify that the UNIQUE constraint was saved in the information schema.
		$result = $this->assertQuery( 'SELECT * FROM information_schema.table_constraints WHERE table_name = "t"' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			(object) array(
				'CONSTRAINT_CATALOG' => 'def',
				'CONSTRAINT_SCHEMA'  => 'wp',
				'CONSTRAINT_NAME'    => 'idx_value',
				'TABLE_SCHEMA'       => 'wp',
				'TABLE_NAME'         => 't',
				'CONSTRAINT_TYPE'    => 'UNIQUE',
				'ENFORCED'           => 'YES',
			),
			$result[0]
		);

		// Verify that the index exists in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => 't__idx_value',
				'unique'  => '1',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCreateFulltextIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value TEXT)' );
		$this->assertQuery( 'CREATE FULLTEXT INDEX idx_value ON t (value)' );

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'FULLTEXT', $result[0]->Index_type );

		// Verify that the index exists in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => 't__idx_value',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCreateSpatialIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value POINT NOT NULL)' );
		$this->assertQuery( 'CREATE SPATIAL INDEX idx_value ON t (value)' );

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'SPATIAL', $result[0]->Index_type );

		// Verify that the index exists in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => 't__idx_value',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCreateIndexWithOrder(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value VARCHAR(255))' );
		$this->assertQuery( 'CREATE INDEX idx_value ON t (value DESC)' );

		// Verify that the order was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'D', $result[0]->Collation );

		// Verify that the order is included in the CREATE TABLE statement.
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertCount( 1, $result );
		$this->assertSame(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  `value` varchar(255) DEFAULT NULL,',
					'  KEY `idx_value` (`value` DESC)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		// Verify that the order is defined in the SQLite index.
		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_xinfo('t__idx_value') WHERE cid != -1" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seqno' => '0',
				'cid'   => '1',
				'name'  => 'value',
				'desc'  => '1',
				'coll'  => 'NOCASE',
				'key'   => '1',
			),
			$result[0]
		);
	}

	public function testCreateIndexWithComment(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, value INT)' );
		$this->assertQuery( 'CREATE INDEX idx_value ON t (value) COMMENT "Test comment"' );

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'Test comment', $result[0]->Index_comment );

		// Verify that the index exists in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				'seq'     => '0',
				'name'    => 't__idx_value',
				'unique'  => '0',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);
	}

	public function testCreateIndexWithDuplicateName(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, val1 INT, val2 INT)' );
		$this->assertQuery( 'CREATE INDEX idx_value ON t (val1)' );

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "1061 Duplicate key name 'idx_value'" );

		$this->assertQuery( 'CREATE INDEX idx_value ON t (val2)' );
	}

	public function testCreateIndexOnNonExistentColumn(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "SQLSTATE[42000]: Syntax error or access violation: 1072 Key column 'val' doesn't exist in table" );

		$this->assertQuery( 'CREATE INDEX idx_value ON t (val)' );
	}

	public function testCreateComplexIndex(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				name TEXT,
				score INT,
				created_at DATETIME
			)'
		);

		$this->assertQuery(
			'CREATE UNIQUE INDEX idx_complex
			ON t (score ASC, name(16) DESC, created_at DESC)
			USING BTREE
			COMMENT "Test comment"
			ALGORITHM INPLACE
			LOCK SHARED'
		);

		// Verify that the index was saved in the information schema.
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int NOT NULL,',
					'  `name` text DEFAULT NULL,',
					'  `score` int DEFAULT NULL,',
					'  `created_at` datetime DEFAULT NULL,',
					'  PRIMARY KEY (`id`),',
					"  UNIQUE KEY `idx_complex` (`score`, `name`(16) DESC, `created_at` DESC) COMMENT 'Test comment'",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		// Verify that the index exists in the SQLite database.
		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_list('t') WHERE origin != 'pk'" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertSame(
			array(
				'seq'     => '0',
				'name'    => 't__idx_complex',
				'unique'  => '1',
				'origin'  => 'c',
				'partial' => '0',
			),
			$result[0]
		);

		$result = $this->engine
			->execute_sqlite_query( "SELECT * FROM pragma_index_xinfo('t__idx_complex') WHERE cid != -1" )
			->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 3, $result );
		$this->assertEquals(
			array(
				'seqno' => '0',
				'cid'   => '2',
				'name'  => 'score',
				'desc'  => '0',
				'coll'  => 'BINARY',
				'key'   => '1',
			),
			$result[0]
		);
		$this->assertEquals(
			array(
				'seqno' => '1',
				'cid'   => '1',
				'name'  => 'name',
				'desc'  => '1',
				'coll'  => 'NOCASE',
				'key'   => '1',
			),
			$result[1]
		);
		$this->assertEquals(
			array(
				'seqno' => '2',
				'cid'   => '3',
				'name'  => 'created_at',
				'desc'  => '1',
				'coll'  => 'NOCASE',
				'key'   => '1',
			),
			$result[2]
		);
	}

	public function testDropIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, val_unique INT UNIQUE, val_index INT)' );
		$this->assertQuery( 'CREATE INDEX idx_val_index ON t (val_index)' );

		// Verify that the indexes were saved in the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 3, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );
		$this->assertEquals( 'val_unique', $result[1]->Key_name );
		$this->assertEquals( 'idx_val_index', $result[2]->Key_name );

		// Verify that the indexes exist in the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 3, $result );
		$this->assertEquals( 't__idx_val_index', $result[0]['name'] );
		$this->assertEquals( 't__val_unique', $result[1]['name'] );
		$this->assertEquals( 'sqlite_autoindex_t_1', $result[2]['name'] );

		// DROP the explicitly named index.
		$this->assertQuery( 'DROP INDEX idx_val_index ON t' );

		// Verify that the index was removed from the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 2, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );
		$this->assertEquals( 'val_unique', $result[1]->Key_name );

		// Verify that the index was removed from the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 2, $result );
		$this->assertEquals( 't__val_unique', $result[0]['name'] );
		$this->assertEquals( 'sqlite_autoindex_t_1', $result[1]['name'] );

		// DROP the UNIQUE index.
		$this->assertQuery( 'DROP INDEX val_unique ON t' );

		// Verify that the index was removed from the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );

		// Verify that the index was removed from the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'sqlite_autoindex_t_1', $result[0]['name'] );

		// DROP the PRIMARY KEY index.
		$this->assertQuery( 'DROP INDEX `PRIMARY` ON t' );

		// Verify that the index was removed from the information schema.
		$result = $this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertCount( 0, $result );

		// Verify that the index was removed from the SQLite database.
		$result = $this->engine->execute_sqlite_query( "PRAGMA index_list('t')" )->fetchAll( PDO::FETCH_ASSOC );
		$this->assertCount( 0, $result );
	}

	public function testComplexInformationSchemaQueries(): void {
		$create_table_query = <<<END
CREATE TABLE `wp_users` (
  `ID` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_login` varchar(60) NOT NULL DEFAULT '',
  `user_pass` varchar(255) NOT NULL DEFAULT '',
  `user_nicename` varchar(50) NOT NULL DEFAULT '',
  `user_email` varchar(100) NOT NULL DEFAULT '',
  `user_url` varchar(100) NOT NULL DEFAULT '',
  `user_registered` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  `user_activation_key` varchar(255) NOT NULL DEFAULT '',
  `user_status` int(11) NOT NULL DEFAULT '0',
  `display_name` varchar(250) NOT NULL DEFAULT '',
  PRIMARY KEY (`ID`),
  KEY `user_login_key` (`user_login`),
  KEY `user_nicename` (`user_nicename`),
  KEY `user_email` (`user_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
END;

		$this->assertQuery( $create_table_query );

		// 1) JOIN multiple information schema tables.
		$result = $this->assertQuery(
			"SELECT
				cols.DATA_TYPE,
				stats.INDEX_NAME,
				stats.COLUMN_NAME
			FROM INFORMATION_SCHEMA.COLUMNS AS cols
			JOIN INFORMATION_SCHEMA.STATISTICS AS stats
				ON cols.TABLE_SCHEMA = stats.TABLE_SCHEMA
				AND cols.TABLE_NAME = stats.TABLE_NAME
				AND cols.COLUMN_NAME = stats.COLUMN_NAME
			WHERE
				cols.TABLE_SCHEMA = 'wp'
				AND cols.TABLE_NAME = 'wp_users'
			ORDER BY INDEX_NAME ASC"
		);

		$this->assertCount( 4, $result );
		$this->assertEquals(
			(object) array(
				'DATA_TYPE'   => 'bigint',
				'INDEX_NAME'  => 'PRIMARY',
				'COLUMN_NAME' => 'ID',
			),
			$result[0]
		);
		$this->assertEquals(
			(object) array(
				'DATA_TYPE'   => 'varchar',
				'INDEX_NAME'  => 'user_email',
				'COLUMN_NAME' => 'user_email',
			),
			$result[1]
		);
		$this->assertEquals(
			(object) array(
				'DATA_TYPE'   => 'varchar',
				'INDEX_NAME'  => 'user_login_key',
				'COLUMN_NAME' => 'user_login',
			),
			$result[2]
		);
		$this->assertEquals(
			(object) array(
				'DATA_TYPE'   => 'varchar',
				'INDEX_NAME'  => 'user_nicename',
				'COLUMN_NAME' => 'user_nicename',
			),
			$result[3]
		);

		// 2) UNION, DISTINCT, and CTEs with information schema tables.
		$result = $this->assertQuery(
			"WITH
				cols AS (
					SELECT COLUMN_NAME AS column_name
					FROM INFORMATION_SCHEMA.COLUMNS
					WHERE TABLE_SCHEMA = 'wp' AND TABLE_NAME = 'wp_users'
				),
				indexes AS (
					SELECT DISTINCT INDEX_NAME AS index_name
					FROM INFORMATION_SCHEMA.STATISTICS
					WHERE TABLE_SCHEMA = 'wp' AND TABLE_NAME = 'wp_users'
				)
			SELECT CONCAT(column_name, ' (column)') AS name
			FROM cols
			UNION ALL
			SELECT CONCAT(index_name, ' (index)') AS name
			FROM indexes
			ORDER BY name"
		);

		$this->assertCount( 14, $result );
		$this->assertEquals( 'ID (column)', $result[0]->name );
		$this->assertEquals( 'PRIMARY (index)', $result[1]->name );
		$this->assertEquals( 'display_name (column)', $result[2]->name );
		$this->assertEquals( 'user_activation_key (column)', $result[3]->name );
		$this->assertEquals( 'user_email (column)', $result[4]->name );
		$this->assertEquals( 'user_email (index)', $result[5]->name );
		$this->assertEquals( 'user_login (column)', $result[6]->name );
		$this->assertEquals( 'user_login_key (index)', $result[7]->name );
		$this->assertEquals( 'user_nicename (column)', $result[8]->name );
		$this->assertEquals( 'user_nicename (index)', $result[9]->name );
		$this->assertEquals( 'user_pass (column)', $result[10]->name );
		$this->assertEquals( 'user_registered (column)', $result[11]->name );
		$this->assertEquals( 'user_status (column)', $result[12]->name );
		$this->assertEquals( 'user_url (column)', $result[13]->name );

		// 3) SHOW CREATE TABLE should preserve all the CREATE TABLE metadata.
		$result = $this->assertQuery( 'SHOW CREATE TABLE wp_users' );
		$this->assertCount( 1, $result );
		$this->assertEquals( $create_table_query, $result[0]->{'Create Table'} );
	}

	public function testDatabaseNameEmpty(): void {
		$pdo_class = PHP_VERSION_ID >= 80400 ? Pdo\Sqlite::class : PDO::class;
		$pdo       = new $pdo_class( 'sqlite::memory:' );
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'The database name cannot be empty.' );
		new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=',
			null,
			null,
			array( 'sqlite_pdo' => $pdo )
		);
	}

	public function testSelectColumnNames(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, name VARCHAR(255))' );
		$this->assertQuery( 'INSERT INTO t (id, name) VALUES (1, "John"), (2, "Jane")' );

		// Literal with a NULL byte (no explicit alias).
		$result = $this->assertQuery( "SELECT 'abc\0def'" );
		$this->assertSame( array( 'abc' ), array_keys( (array) $result[0] ) );

		// Literal with a NULL byte (with an explicit alias).
		$result = $this->assertQuery( "SELECT 'abc\0def' AS `col1`" );
		$this->assertSame( array( 'col1' ), array_keys( (array) $result[0] ) );

		// National string literals (no explicit alias).
		$result = $this->assertQuery( "SELECT N'abc', n'it''s'" );
		$this->assertSame( array( 'abc', "it's" ), array_keys( (array) $result[0] ) );

		// Columns (no explicit alias).
		$result = $this->assertQuery( 'SELECT id, name FROM t' );
		$this->assertSame( array( 'id', 'name' ), array_keys( (array) $result[0] ) );

		// Columns with an explicit alias.
		$result = $this->assertQuery( 'SELECT id AS alias_id, name AS alias_name FROM t' );
		$this->assertSame( array( 'alias_id', 'alias_name' ), array_keys( (array) $result[0] ) );

		// Expressions (no explicit alias).
		$result = $this->assertQuery( 'SELECT id + 1, (2 + 3) FROM t' );
		$this->assertSame( array( 'id + 1', '(2 + 3)' ), array_keys( (array) $result[0] ) );

		// Expressions with an explicit alias.
		$result = $this->assertQuery( 'SELECT id + 1 AS alias_id, (2 + 3) AS alias_numbers FROM t' );
		$this->assertSame( array( 'alias_id', 'alias_numbers' ), array_keys( (array) $result[0] ) );

		// Function calls (no explicit alias).
		$result = $this->assertQuery( "SELECT CONCAT('a', 'b')" );
		$this->assertSame( array( "CONCAT('a', 'b')" ), array_keys( (array) $result[0] ) );

		// Function calls with an explicit alias.
		$result = $this->assertQuery( "SELECT CONCAT('a', 'b') AS alias_concat" );
		$this->assertSame( array( 'alias_concat' ), array_keys( (array) $result[0] ) );
	}

	public function testSetStatement(): void {
		$this->assertQuery( 'SET NAMES utf8mb4' );
		$this->assertQuery( 'SET CHARSET utf8mb4' );
		$this->assertQuery( 'SET CHARACTER SET utf8mb4' );
	}

	public function testBuiltInSystemVariables(): void {
		$result = $this->assertQuery( 'SELECT @@version' );
		$this->assertSame( '8.0.38-mysql-on-sqlite-' . SQLITE_DRIVER_VERSION, $result[0]->{'@@version'} );

		$result = $this->assertQuery( 'SELECT @@version_comment' );
		$this->assertSame( 'MySQL on SQLite', $result[0]->{'@@version_comment'} );
	}

	public function testSessionSystemVariables(): void {
		$this->assertQuery( "SET character_set_client = 'latin1'" );
		$result = $this->assertQuery( 'SELECT @@character_set_client' );
		$this->assertSame( 'latin1', $result[0]->{'@@character_set_client'} );

		$this->assertQuery( "SET @@character_set_client = 'utf8mb3'" );
		$result = $this->assertQuery( 'SELECT @@character_set_client' );
		$this->assertSame( 'utf8mb3', $result[0]->{'@@character_set_client'} );

		$this->assertQuery( "SET @@session.character_set_client = 'utf8mb4'" );
		$result = $this->assertQuery( 'SELECT @@session.character_set_client' );
		$this->assertSame( 'utf8mb4', $result[0]->{'@@session.character_set_client'} );
	}

	public function testSystemVariablesWithKeywords(): void {
		$this->assertQuery( 'SET default_storage_engine = InnoDB' );
		$result = $this->assertQuery( 'SELECT @@default_storage_engine' );
		$this->assertSame( 'InnoDB', $result[0]->{'@@default_storage_engine'} );

		$this->assertQuery( 'SET default_collation_for_utf8mb4 = utf8mb4_0900_ai_ci' );
		$result = $this->assertQuery( 'SELECT @@default_collation_for_utf8mb4' );
		$this->assertSame( 'utf8mb4_0900_ai_ci', $result[0]->{'@@default_collation_for_utf8mb4'} );

		$this->assertQuery( 'SET resultset_metadata = FULL' );
		$result = $this->assertQuery( 'SELECT @@resultset_metadata' );
		$this->assertSame( 'FULL', $result[0]->{'@@resultset_metadata'} );

		$this->assertQuery( 'SET session_track_gtids = OWN_GTID' );
		$result = $this->assertQuery( 'SELECT @@session_track_gtids' );
		$this->assertSame( 'OWN_GTID', $result[0]->{'@@session_track_gtids'} );

		$this->assertQuery( 'SET session_track_transaction_info = STATE' );
		$result = $this->assertQuery( 'SELECT @@session_track_transaction_info' );
		$this->assertSame( 'STATE', $result[0]->{'@@session_track_transaction_info'} );

		$this->assertQuery( 'SET transaction_isolation = SERIALIZABLE' );
		$result = $this->assertQuery( 'SELECT @@transaction_isolation' );
		$this->assertSame( 'SERIALIZABLE', $result[0]->{'@@transaction_isolation'} );

		$this->assertQuery( 'SET use_secondary_engine = FORCED' );
		$result = $this->assertQuery( 'SELECT @@use_secondary_engine' );
		$this->assertSame( 'FORCED', $result[0]->{'@@use_secondary_engine'} );
	}

	public function testSystemVariablesWithBooleanValues(): void {
		$this->assertQuery( 'SET autocommit = ON, big_tables = OFF' );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( 'SET autocommit = on, big_tables = off' );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( "SET autocommit = 'ON', big_tables = 'OFF'" );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( "SET autocommit = 'on', big_tables = 'off'" );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( 'SET autocommit = TRUE, big_tables = FALSE' );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( 'SET autocommit = true, big_tables = false' );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( 'SET autocommit = 1, big_tables = 0' );
		$result = $this->assertQuery( 'SELECT @@autocommit, @@big_tables' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );
	}

	public function testSystemVariablesWithOnOffValues(): void {
		$this->assertQuery( 'SET autocommit = ON' );
		$result = $this->assertQuery( 'SELECT @@autocommit' );
		$this->assertSame( '1', $result[0]->{'@@autocommit'} );

		$this->assertQuery( 'SET big_tables = OFF' );
		$result = $this->assertQuery( 'SELECT @@big_tables' );
		$this->assertSame( '0', $result[0]->{'@@big_tables'} );

		$this->assertQuery( 'SET end_markers_in_json = ON' );
		$result = $this->assertQuery( 'SELECT @@end_markers_in_json' );
		$this->assertSame( '1', $result[0]->{'@@end_markers_in_json'} );

		$this->assertQuery( 'SET explicit_defaults_for_timestamp = OFF' );
		$result = $this->assertQuery( 'SELECT @@explicit_defaults_for_timestamp' );
		$this->assertSame( '0', $result[0]->{'@@explicit_defaults_for_timestamp'} );

		$this->assertQuery( 'SET keep_files_on_create = ON' );
		$result = $this->assertQuery( 'SELECT @@keep_files_on_create' );
		$this->assertSame( '1', $result[0]->{'@@keep_files_on_create'} );

		$this->assertQuery( 'SET old_alter_table = OFF' );
		$result = $this->assertQuery( 'SELECT @@old_alter_table' );
		$this->assertSame( '0', $result[0]->{'@@old_alter_table'} );

		$this->assertQuery( 'SET print_identified_with_as_hex = ON' );
		$result = $this->assertQuery( 'SELECT @@print_identified_with_as_hex' );
		$this->assertSame( '1', $result[0]->{'@@print_identified_with_as_hex'} );

		$this->assertQuery( 'SET require_row_format = OFF' );
		$result = $this->assertQuery( 'SELECT @@require_row_format' );
		$this->assertSame( '0', $result[0]->{'@@require_row_format'} );

		$this->assertQuery( 'SET select_into_disk_sync = ON' );
		$result = $this->assertQuery( 'SELECT @@select_into_disk_sync' );
		$this->assertSame( '1', $result[0]->{'@@select_into_disk_sync'} );

		$this->assertQuery( 'SET session_track_gtids = OFF' );
		$result = $this->assertQuery( 'SELECT @@session_track_gtids' );
		// @TODO: For session_track_gtids, the value should be OFF, not 0.
		//$this->assertSame( 'OFF', $result[0]->{'@@session_track_gtids'} );

		$this->assertQuery( 'SET session_track_schema = ON' );
		$result = $this->assertQuery( 'SELECT @@session_track_schema' );
		$this->assertSame( '1', $result[0]->{'@@session_track_schema'} );

		$this->assertQuery( 'SET session_track_state_change = OFF' );
		$result = $this->assertQuery( 'SELECT @@session_track_state_change' );
		$this->assertSame( '0', $result[0]->{'@@session_track_state_change'} );

		$this->assertQuery( 'SET session_track_transaction_info = OFF' );
		$result = $this->assertQuery( 'SELECT @@session_track_transaction_info' );
		// @TODO: For session_track_transaction_info, the value should be OFF, not 0.
		//$this->assertSame( 'OFF', $result[0]->{'@@session_track_transaction_info'} );

		$this->assertQuery( 'SET show_create_table_skip_secondary_engine = ON' );
		$result = $this->assertQuery( 'SELECT @@show_create_table_skip_secondary_engine' );
		$this->assertSame( '1', $result[0]->{'@@show_create_table_skip_secondary_engine'} );

		$this->assertQuery( 'SET show_create_table_verbosity = OFF' );
		$result = $this->assertQuery( 'SELECT @@show_create_table_verbosity' );
		$this->assertSame( '0', $result[0]->{'@@show_create_table_verbosity'} );

		$this->assertQuery( 'SET sql_auto_is_null = ON' );
		$result = $this->assertQuery( 'SELECT @@sql_auto_is_null' );
		$this->assertSame( '1', $result[0]->{'@@sql_auto_is_null'} );

		$this->assertQuery( 'SET sql_big_selects = OFF' );
		$result = $this->assertQuery( 'SELECT @@sql_big_selects' );
		$this->assertSame( '0', $result[0]->{'@@sql_big_selects'} );

		$this->assertQuery( 'SET sql_buffer_result = ON' );
		$result = $this->assertQuery( 'SELECT @@sql_buffer_result' );
		$this->assertSame( '1', $result[0]->{'@@sql_buffer_result'} );

		$this->assertQuery( 'SET sql_safe_updates = OFF' );
		$result = $this->assertQuery( 'SELECT @@sql_safe_updates' );
		$this->assertSame( '0', $result[0]->{'@@sql_safe_updates'} );

		$this->assertQuery( 'SET sql_warnings = ON' );
		$result = $this->assertQuery( 'SELECT @@sql_warnings' );
		$this->assertSame( '1', $result[0]->{'@@sql_warnings'} );

		$this->assertQuery( 'SET transaction_read_only = OFF' );
		$result = $this->assertQuery( 'SELECT @@transaction_read_only' );
		$this->assertSame( '0', $result[0]->{'@@transaction_read_only'} );
	}

	public function testUserVariables(): void {
		$this->assertQuery( 'SET @my_var = 1' );
		$result = $this->assertQuery( 'SELECT @my_var' );
		$this->assertEquals( 1, $result[0]->{'@my_var'} );

		$this->assertQuery( 'SET @my_var = @my_var + 1' );
		$result = $this->assertQuery( 'SELECT @my_var' );
		$this->assertEquals( 2, $result[0]->{'@my_var'} );

		$this->assertQuery( 'SET @my_var = @my_var + 1' );
		$result = $this->assertQuery( 'SELECT @my_var' );
		$this->assertEquals( 3, $result[0]->{'@my_var'} );
	}

	public function testVariableBackupAndRestoreForDumps(): void {
		// Set and backup variables.
		$this->assertQuery( '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;' );
		$this->assertQuery( '/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;' );
		$this->assertQuery( '/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;' );
		$this->assertQuery( '/*!50503 SET NAMES utf8mb4 */;' );
		$this->assertQuery( '/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;' );
		$this->assertQuery( "/*!40103 SET TIME_ZONE='+00:00' */;" );
		$this->assertQuery( '/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;' );
		$this->assertQuery( '/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;' );
		$this->assertQuery( "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;" );
		$this->assertQuery( '/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;' );
		$this->assertQuery( '/*!40101 SET @saved_cs_client = @@character_set_client */; ' );
		$this->assertQuery( '/*!50503 SET character_set_client = utf8mb4 */;' );

		// Restore variables.
		$this->assertQuery( '/*!40101 SET character_set_client = @saved_cs_client */;' );
		$this->assertQuery( '/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;' );
		$this->assertQuery( '/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;' );
		$this->assertQuery( '/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;' );
		$this->assertQuery( '/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;' );
		$this->assertQuery( '/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;' );
		$this->assertQuery( '/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;' );
		$this->assertQuery( '/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;' );
		$this->assertQuery( '/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;' );
	}

	public function testLockingStatements(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		// When there is no lock, UNLOCK statement shouldn't fail.
		$this->assertQuery( 'UNLOCK TABLES' );

		// READ LOCK.
		$this->assertQuery( 'LOCK TABLES t READ' );
		$this->assertQuery( 'UNLOCK TABLES' );

		// WRITE LOCK.
		$this->assertQuery( 'LOCK TABLES t WRITE' );
		$this->assertQuery( 'UNLOCK TABLES' );

		// LOCK inside a transaction.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'LOCK TABLES t WRITE' );
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertQuery( 'COMMIT' );

		// Transaction inside LOCK statements.
		$this->assertQuery( 'LOCK TABLES t WRITE' );
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'COMMIT' );
		$this->assertQuery( 'UNLOCK TABLES' );
	}

	/**
	 * @dataProvider dataTransactionsAfterTableLock
	 */
	public function testUnlockTablesDoesNotCommitTransactionStartedAfterLock( array $statements ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		foreach ( $statements as $statement ) {
			$this->assertQuery( $statement );
		}
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		// Starting a transaction releases the table lock, so UNLOCK TABLES leaves it open.
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertTrue( $this->engine->inTransaction() );
		$this->assertQuery( 'ROLLBACK' );
		$this->assertFalse( $this->engine->inTransaction() );
		$result = $this->assertQuery( 'SELECT id FROM t' );
		$this->assertSame( array(), array_column( $result, 'id' ) );
	}

	public static function dataTransactionsAfterTableLock(): array {
		return array(
			'start transaction'           => array( array( 'LOCK TABLES t WRITE', 'START TRANSACTION' ) ),
			'start transaction via BEGIN' => array( array( 'LOCK TABLES t WRITE', 'BEGIN' ) ),
			'start after commit'          => array( array( 'LOCK TABLES t WRITE', 'COMMIT', 'START TRANSACTION' ) ),
			'start after rollback'        => array( array( 'LOCK TABLES t WRITE', 'ROLLBACK', 'START TRANSACTION' ) ),
		);
	}

	public function testLockNonExistentTableForRead(): void {
		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( "Table 'wp.t' doesn't exist" );
		$this->assertQuery( 'LOCK TABLES t READ' );
	}

	public function testLockNonExistentTableForWrite(): void {
		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( "Table 'wp.t' doesn't exist" );
		$this->assertQuery( 'LOCK TABLES t WRITE' );
	}

	public function testLockMultipleWithNonExistentTable(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT)' );
		$this->assertQuery( 'CREATE TABLE t3 (id INT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( "Table 'wp.t2' doesn't exist" );
		$this->assertQuery( 'LOCK TABLES t1 READ, t2 READ, t3 WRITE' );
	}

	public function testLockTemporaryTables(): void {
		$this->assertQuery( 'CREATE TEMPORARY TABLE t1 (id INT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE t3 (id INT)' );
		$this->assertQuery( 'LOCK TABLES t1 READ, t2 READ, t3 WRITE' );
		$this->assertQuery( 'UNLOCK TABLES' );
	}

	public function testLockTablesWithQuotedIdentifiers(): void {
		$this->assertQuery( 'CREATE TABLE `table name` (id INT)' );
		$this->assertQuery( 'CREATE TABLE `select` (id INT)' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE `temp``table` (id INT)' );

		$this->assertQuery( 'LOCK TABLES `table name` READ, `select` WRITE, `temp``table` WRITE' );
		$this->assertQuery( 'UNLOCK TABLES' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( "Table 'wp.missing table' doesn't exist" );
		$this->assertQuery( 'LOCK TABLES `missing table` READ' );
	}

	public function testLockTableWithDotInName(): void {
		// "main.t" is a table name, not table "t" in the SQLite "main" schema.
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( "Table 'wp.main.t' doesn't exist" );
		$this->assertQuery( 'LOCK TABLES `main.t` READ' );
	}

	public function testTransactionSavepoints(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( array( '1' ), (array) array_column( $result, 'id' ) );

		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (2)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( array( '1', '2' ), (array) array_column( $result, 'id' ) );

		$this->assertQuery( 'SAVEPOINT sp2' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (3)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( array( '1', '2', '3' ), (array) array_column( $result, 'id' ) );

		$this->assertQuery( 'ROLLBACK TO SAVEPOINT sp1' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( array( '1' ), (array) array_column( $result, 'id' ) );

		$this->assertQuery( 'RELEASE SAVEPOINT sp1' );
		$this->assertQuery( 'ROLLBACK' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( array(), (array) array_column( $result, 'id' ) );
	}

	public function testFailedStatementKeepsTransactionActive(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		// A failed write and a failed read keep the transaction active.
		$this->assertQueryError(
			'INSERT INTO t VALUES (1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id'
		);
		$this->assertTrue( $this->engine->inTransaction() );
		$this->assertQueryError(
			'SELECT * FROM missing_table',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'missing_table' doesn't exist"
		);
		$this->assertTrue( $this->engine->inTransaction() );

		$this->assertQuery( 'INSERT INTO t VALUES (2)' );
		$this->assertQuery( 'COMMIT' );
		$result = $this->assertQuery( 'SELECT id FROM t ORDER BY id' );
		$this->assertSame( array( '1', '2' ), array_column( $result, 'id' ) );
	}

	public function testFailedStatementIsRolledBackInTransaction(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t3 (id INT PRIMARY KEY, t2_id INT, FOREIGN KEY (t2_id) REFERENCES t2 (id))' );
		$this->assertQuery( 'INSERT INTO t1 VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t3 VALUES (1, 1)' );
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t1 VALUES (2)' );

		/*
		 * A multi-table DELETE runs a DELETE query for each table. Deleting
		 * from t1 succeeds, and then deleting from t2 fails on the foreign key.
		 */
		$this->assertQueryError(
			'DELETE t1, t2 FROM t1 JOIN t2 ON t2.id = t1.id',
			'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed'
		);
		$this->assertTrue( $this->engine->inTransaction() );
		$this->assertQuery( 'COMMIT' );

		// The changes of the failed statement are undone, and the rest is kept.
		$result = $this->assertQuery( 'SELECT id FROM t1 ORDER BY id' );
		$this->assertSame( array( '1', '2' ), array_column( $result, 'id' ) );
		$result = $this->assertQuery( 'SELECT id FROM t2' );
		$this->assertSame( array( '1' ), array_column( $result, 'id' ) );
	}

	public function testRollbackToSavepointAfterFailedStatement(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'INSERT INTO t VALUES (2)' );
		$this->assertQueryError(
			'INSERT INTO t VALUES (1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id'
		);

		// The savepoint still exists after the failed statement.
		$this->assertQuery( 'ROLLBACK TO SAVEPOINT sp1' );
		$this->assertQuery( 'COMMIT' );
		$result = $this->assertQuery( 'SELECT id FROM t ORDER BY id' );
		$this->assertSame( array( '1' ), array_column( $result, 'id' ) );
	}

	public function testFailedStatementKeepsTableLock(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );
		$this->assertQuery( 'LOCK TABLES t WRITE' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQueryError(
			'INSERT INTO t VALUES (1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id'
		);

		// UNLOCK TABLES keeps the rows written before the failed statement.
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertFalse( $this->engine->inTransaction() );
		$result = $this->assertQuery( 'SELECT id FROM t' );
		$this->assertSame( array( '1' ), array_column( $result, 'id' ) );
	}

	/**
	 * @dataProvider dataFailedCommits
	 */
	public function testFailedCommitRollsBackTransaction( string $begin_query, string $commit_query ): void {
		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE c (id INT PRIMARY KEY, p_id INT, FOREIGN KEY (p_id) REFERENCES p (id))' );
		$this->assertQuery( $begin_query );

		// Make the commit fail by deferring a foreign key check to it.
		$this->sqlite->exec( 'PRAGMA defer_foreign_keys = ON' );
		$this->assertQuery( 'INSERT INTO c VALUES (1, 1)' );
		$this->assertQueryError(
			$commit_query,
			'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed'
		);

		// Like MySQL, the failed commit rolls back the transaction.
		$this->assertFalse( $this->engine->inTransaction() );
		$result = $this->assertQuery( 'SELECT id FROM c' );
		$this->assertSame( array(), array_column( $result, 'id' ) );

		// The table lock is released, so UNLOCK TABLES doesn't commit a new transaction.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertTrue( $this->engine->inTransaction() );
	}

	public static function dataFailedCommits(): array {
		return array(
			'COMMIT'                     => array( 'BEGIN', 'COMMIT' ),
			'UNLOCK TABLES'              => array( 'LOCK TABLES c WRITE', 'UNLOCK TABLES' ),
			'implicit START TRANSACTION' => array( 'BEGIN', 'START TRANSACTION' ),
			'implicit BEGIN'             => array( 'BEGIN', 'BEGIN' ),
			'implicit LOCK TABLES'       => array( 'BEGIN', 'LOCK TABLES p WRITE' ),
		);
	}

	public function testFailedStatementRolledBackBySqliteEndsTransaction(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );

		// Some SQLite errors roll back the whole transaction. Emulate them with a trigger.
		$this->sqlite->exec(
			"CREATE TRIGGER t_rollback BEFORE INSERT ON t WHEN NEW.id = 2 BEGIN SELECT RAISE(ROLLBACK, 'Rolled back'); END"
		);

		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQueryError(
			'INSERT INTO t VALUES (2)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 Rolled back'
		);

		// The transaction and its savepoints are gone.
		$this->assertFalse( $this->engine->inTransaction() );
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp1',
			'SQLSTATE[42000]: Syntax error or access violation: 1305 SAVEPOINT sp1 does not exist'
		);

		// Without a transaction, the same error leaves the connection usable.
		$this->assertQueryError(
			'INSERT INTO t VALUES (2)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 Rolled back'
		);
		$this->assertFalse( $this->engine->inTransaction() );
		$this->assertQuery( 'INSERT INTO t VALUES (3)' );
		$result = $this->assertQuery( 'SELECT id FROM t' );
		$this->assertSame( array( '3' ), array_column( $result, 'id' ) );
	}

	public function testFailedStatementRolledBackBySqliteReleasesTableLock(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );

		// Some SQLite errors roll back the whole transaction. Emulate them with a trigger.
		$this->sqlite->exec(
			"CREATE TRIGGER t_rollback BEFORE INSERT ON t WHEN NEW.id = 2 BEGIN SELECT RAISE(ROLLBACK, 'Rolled back'); END"
		);

		$this->assertQuery( 'LOCK TABLES t WRITE' );
		$this->assertQueryError(
			'INSERT INTO t VALUES (2)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 Rolled back'
		);
		$this->assertFalse( $this->engine->inTransaction() );

		// The table lock is released, so UNLOCK TABLES doesn't commit a new transaction.
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertTrue( $this->engine->inTransaction() );
	}

	public function testSavepointWithoutTransactionDoesNotStartTransaction(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, v INT)' );
		$this->assertQuery( 'INSERT INTO t (id, v) VALUES (1, 1)' );

		// With autocommit, each statement forms its own transaction, so a savepoint
		// is discarded as soon as the SAVEPOINT statement completes.
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertFalse( $this->engine->inTransaction() );

		// The write must succeed and be committed immediately.
		$this->assertQuery( 'UPDATE t SET v = 2 WHERE id = 1' );
		$this->assertFalse( $this->engine->inTransaction() );
		$result = $this->assertQuery( 'SELECT v FROM t WHERE id = 1' );
		$this->assertSame( '2', $result[0]->v );

		// The savepoint is no longer available.
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp1',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp1' )
		);
	}

	public function testReleaseSavepointWithoutTransaction(): void {
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQueryError(
			'RELEASE SAVEPOINT sp1',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp1' )
		);
	}

	/**
	 * @dataProvider missingSavepointStatements
	 */
	public function testMissingSavepointDoesNotRollbackTransaction( string $statement ): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT existing' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		$this->assertQueryError(
			$statement,
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'missing' )
		);

		$this->assertTrue( $this->engine->inTransaction() );
		$this->assertSame( '1', $this->assertQuery( 'SELECT id FROM t' )[0]->id );

		$this->assertQuery( 'ROLLBACK TO SAVEPOINT existing' );
		$this->assertQuery( 'RELEASE SAVEPOINT existing' );
		$this->assertQuery( 'COMMIT' );
		$this->assertSame( array(), $this->assertQuery( 'SELECT id FROM t' ) );
	}

	public static function missingSavepointStatements(): array {
		return array(
			'ROLLBACK TO SAVEPOINT' => array( 'ROLLBACK TO SAVEPOINT missing' ),
			'RELEASE SAVEPOINT'     => array( 'RELEASE SAVEPOINT missing' ),
		);
	}

	public function testDuplicateSavepointNameReplacesOldSavepoint(): void {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'SAVEPOINT sp2' );
		$this->assertQuery( 'SAVEPOINT sp1' );

		// Releasing the replacement must leave sp2 available.
		$this->assertQuery( 'RELEASE SAVEPOINT sp1' );
		$this->assertQuery( 'ROLLBACK TO SAVEPOINT sp2' );

		// The original sp1 must remain unavailable.
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp1',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp1' )
		);
	}

	public function testReleaseSavepointDeletesNestedSavepoints(): void {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'SAVEPOINT sp2' );
		$this->assertQuery( 'RELEASE SAVEPOINT sp1' );
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp2',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp2' )
		);
	}

	public function testRollbackToSavepointDeletesNestedSavepoints(): void {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'SAVEPOINT sp2' );
		$this->assertQuery( 'ROLLBACK TO SAVEPOINT sp1' );
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp2',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp2' )
		);
	}

	public function testCommitDeletesSavepoints(): void {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'COMMIT' );
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp1',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp1' )
		);
	}

	public function testRollbackDeletesSavepoints(): void {
		$this->assertQuery( 'BEGIN' );
		$this->assertQuery( 'SAVEPOINT sp1' );
		$this->assertQuery( 'ROLLBACK' );
		$this->assertQueryError(
			'ROLLBACK TO SAVEPOINT sp1',
			sprintf( self::SAVEPOINT_DOES_NOT_EXIST_ERROR, 'sp1' )
		);
	}

	public function testRowLeveLockingClauses() {
		$this->assertQuery( 'CREATE TABLE t (name VARCHAR(255), value VARCHAR(255))' );
		$this->query( "INSERT INTO t (name, value) VALUES ('test_lock', '123')" );

		// FOR UPDATE
		$res = $this->assertQuery( "SELECT value FROM t WHERE name = 'test_lock' FOR UPDATE" );
		$this->assertEquals( '123', $res[0]->value );

		// FOR SHARE
		$res = $this->assertQuery( "SELECT value FROM t WHERE name = 'test_lock' FOR SHARE" );
		$this->assertEquals( '123', $res[0]->value );

		// LOCK IN SHARE MODE
		$res = $this->assertQuery( "SELECT value FROM t WHERE name = 'test_lock' LOCK IN SHARE MODE" );
		$this->assertEquals( '123', $res[0]->value );

		// SKIP LOCKED
		$res = $this->assertQuery( "SELECT value FROM t WHERE name = 'test_lock' FOR UPDATE SKIP LOCKED" );
		$this->assertEquals( '123', $res[0]->value );

		// NOWAIT
		$res = $this->assertQuery( "SELECT value FROM t WHERE name = 'test_lock' FOR UPDATE NOWAIT" );
		$this->assertEquals( '123', $res[0]->value );
	}

	public function testSelectOrderByAmbiguousColumnResolution(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );
		$this->assertQuery( 'INSERT INTO t1 (id, name) VALUES (1, "A1"), (2, "A2")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (1, "B2"), (2, "B1")' );

		// The "name" column will be resolved to "t1.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t1.name FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name DESC' );
		$this->assertEquals(
			array(
				(object) array( 'name' => 'A2' ),
				(object) array( 'name' => 'A1' ),
			),
			$result
		);

		// The "name" column will be resolved to "t2.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t2.name FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name DESC' );
		$this->assertEquals(
			array(
				(object) array( 'name' => 'B2' ),
				(object) array( 'name' => 'B1' ),
			),
			$result
		);

		// The "name" column will be resolved to "t1.name", the "id" column will be resolved to "t2.id".
		$this->assertQuery( 'INSERT INTO t1 (id, name) VALUES (3, "A2")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (3, "A2")' );
		$result = $this->assertQuery( 'SELECT t2.id, t1.name FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name, id DESC' );
		$this->assertEquals(
			array(
				(object) array(
					'id'   => '1',
					'name' => 'A1',
				),
				(object) array(
					'id'   => '3',
					'name' => 'A2',
				),
				(object) array(
					'id'   => '2',
					'name' => 'A2',
				),
			),
			$result
		);

		// The "name" column will be resolved to "t1.name" in the subquery and to "t2.name" in the root query.
		$result = $this->assertQuery(
			'
			SELECT t2.name, s.name AS subquery_name
			FROM (SELECT t1.id, t1.name FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name DESC LIMIT 1) s
			JOIN t2 ON true
			ORDER BY name DESC
		'
		);
		$this->assertEquals(
			array(
				(object) array(
					'name'          => 'B2',
					'subquery_name' => 'A2',
				),
				(object) array(
					'name'          => 'B1',
					'subquery_name' => 'A2',
				),
				(object) array(
					'name'          => 'A2',
					'subquery_name' => 'A2',
				),
			),
			$result
		);

		// Parenthesized column reference can be used in both SELECT and ORDER BY lists.
		$result = $this->assertQuery( 'SELECT (t1.name) FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY (((name))) DESC' );
		$this->assertEquals(
			array(
				(object) array( '(t1.name)' => 'A2' ),
				(object) array( '(t1.name)' => 'A2' ),
				(object) array( '(t1.name)' => 'A1' ),
			),
			$result
		);

		/*
		 * With multiple identical aliases and no ambiguous column references,
		 * it just works, although sometimes the order may differ from MySQL.
		 * It may be nondeterministic, but it seems like MySQL picks the first
		 * non-column alias, while SQLite sorts by the first alias in the list.
		 *
		 * When we replace "SELECT t1.name" with "SELECT t2.name" in the query
		 * below, the SQLite order will differ from MySQL.
		 */
		$result = $this->assertQuery(
			"
			SELECT t1.name AS name, CONCAT(t1.name, '-one') AS name, CONCAT(t2.name, '-two') AS name
			FROM t1 JOIN t2 ON t2.id = t1.id
			ORDER BY name DESC
		"
		);
		$this->assertEquals(
			array(
				(object) array( 'name' => 'B1-two' ),
				(object) array( 'name' => 'A2-two' ),
				(object) array( 'name' => 'B2-two' ),
			),
			$result
		);

		/*
		 * The following query fails with "ambiguous column name" in MySQL, but
		 * in SQLite, it works. It's OK to keep this difference as MySQL behaves
		 * rather strangely in this case:
		 *
		 *   1) This is OK in MySQL:
		 *        SELECT t1.name AS col, 123 AS col ... ORDER BY col
		 *   2) This fails in MySQL:
		 *        SELECT t1.name AS col, t2.name AS col ... ORDER BY col
		 */
		$this->assertQuery( 'SELECT t1.name AS col, t2.name AS col FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY col' );
	}

	public function testSelectOrderByAmbiguousColumnError(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT t1.name, t2.name FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name DESC' );
	}


	public function testSelectOrderByAmbiguousColumnErrorWithoutSelectList(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT 1 FROM t1 JOIN t2 ON t2.id = t1.id ORDER BY name' );
	}

	public function testSelectGroupByAmbiguousColumnResolution(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );
		$this->assertQuery( 'INSERT INTO t1 (id, name) VALUES (1, "A"), (2, "A")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (1, "B1"), (2, "B2")' );

		// The "name" column will be resolved to "t1.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t1.name FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY name' );
		$this->assertEquals(
			array( (object) array( 'name' => 'A' ) ),
			$result
		);

		// The "name" column will be resolved to "t2.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t2.name FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY name' );
		$this->assertEquals(
			array(
				(object) array( 'name' => 'B1' ),
				(object) array( 'name' => 'B2' ),
			),
			$result
		);

		// Parenthesized column reference can be used in both SELECT and GROUP BY lists.
		$result = $this->assertQuery( 'SELECT (t1.name) FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY (((name)))' );
		$this->assertEquals(
			array( (object) array( '(t1.name)' => 'A' ) ),
			$result
		);

		/*
		 * The following query fails with "ambiguous column name" in MySQL, but
		 * in SQLite, it works. It's OK to keep this difference as MySQL behaves
		 * rather strangely in this case:
		 *
		 *   1) This is OK in MySQL:
		 *        SELECT t1.name AS col, 123 AS col ... GROUP BY col
		 *   2) This fails in MySQL:
		 *        SELECT t1.name AS col, t2.name AS col ... GROUP BY col
		 */
		$this->assertQuery( 'SELECT t1.name AS col, t2.name AS col FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY col' );
	}

	public function testSelectGroupByAmbiguousColumnError(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT t1.name, t2.name FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY name' );
	}

	public function testSelectGroupByAmbiguousColumnErrorWithoutSelectList(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT 1 FROM t1 JOIN t2 ON t2.id = t1.id GROUP BY name' );
	}

	public function testSelectHavingAmbiguousColumnResolution(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );
		$this->assertQuery( 'INSERT INTO t1 (id, name) VALUES (1, "A"), (2, "A")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (1, "B1"), (2, "B2")' );

		// The "name" column will be resolved to "t1.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t1.name FROM t1 JOIN t2 ON t2.id = t1.id HAVING name' );
		$this->assertEquals( array(), $result );

		// The "name" column will be resolved to "t2.name" as per the SELECT item.
		$result = $this->assertQuery( 'SELECT t2.name FROM t1 JOIN t2 ON t2.id = t1.id HAVING name' );
		$this->assertEquals( array(), $result );

		// Parenthesized column reference can be used in both SELECT and GROUP BY lists.
		$result = $this->assertQuery( 'SELECT (t1.name) FROM t1 JOIN t2 ON t2.id = t1.id HAVING (((name)))' );
		$this->assertEquals( array(), $result );

		/*
		 * The following query fails with "ambiguous column name" in MySQL, but
		 * in SQLite, it works. It's OK to keep this difference as MySQL behaves
		 * rather strangely in this case:
		 *
		 *   1) This is OK in MySQL:
		 *        SELECT t1.name AS col, 123 AS col ... HAVING col
		 *   2) This fails in MySQL:
		 *        SELECT t1.name AS col, t2.name AS col ... HAVING col
		 */
		$this->assertQuery( 'SELECT t1.name AS col, t2.name AS col FROM t1 JOIN t2 ON t2.id = t1.id HAVING col' );
	}

	public function testSelectHavingAmbiguousColumnError(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT t1.name, t2.name FROM t1 JOIN t2 ON t2.id = t1.id HAVING name' );
	}

	public function testSelectHavingAmbiguousColumnErrorWithoutSelectList(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'ambiguous column name: name' );
		$this->assertQuery( 'SELECT 1 FROM t1 JOIN t2 ON t2.id = t1.id HAVING name' );
	}

	public function testRollbackNonExistentTransactionSavepoint(): void {
		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SAVEPOINT sp1 does not exist' );
		$this->assertQuery( 'ROLLBACK TO SAVEPOINT sp1' );
	}

	public function testForeignKeyOnUpdateNoAction(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE NO ACTION)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'UPDATE t1 SET id = 2 WHERE id = 1' );
	}

	public function testForeignKeyOnUpdateRestrict(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE RESTRICT)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'UPDATE t1 SET id = 2 WHERE id = 1' );
	}

	public function testForeignKeyOnUpdateCascade(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE CASCADE)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'UPDATE t1 SET id = 2 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array( (object) array( 'id' => '2' ) ), $result );
	}

	public function testForeignKeyOnUpdateSetNull(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE SET NULL)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'UPDATE t1 SET id = 2 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array( (object) array( 'id' => null ) ), $result );
	}

	public function testForeignKeyOnUpdateSetDefault(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT DEFAULT 0, FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE SET DEFAULT)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'UPDATE t1 SET id = 2 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array( (object) array( 'id' => '0' ) ), $result );
	}

	public function testForeignKeyOnDeleteNoAction(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE NO ACTION)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'DELETE FROM t1 WHERE id = 1' );
	}

	public function testForeignKeyOnDeleteRestrict(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE RESTRICT)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'DELETE FROM t1 WHERE id = 1' );
	}

	public function testForeignKeyOnDeleteCascade(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE CASCADE)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'DELETE FROM t1 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array(), $result );
	}

	public function testForeignKeyOnDeleteSetNull(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE SET NULL)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'DELETE FROM t1 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array( (object) array( 'id' => null ) ), $result );
	}

	public function testForeignKeyOnDeleteSetDefault(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT DEFAULT 0, FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE SET DEFAULT)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t2 (id) VALUES (1)' );

		$this->assertQuery( 'DELETE FROM t1 WHERE id = 1' );
		$result = $this->assertQuery( 'SELECT * FROM t2' );
		$this->assertEquals( array( (object) array( 'id' => '0' ) ), $result );
	}

	public function testInlineReferencesIgnored(): void {
		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t (id INT, a INT REFERENCES p (id))' );

		// The insert succeeds because MySQL ignores inline REFERENCES clauses.
		$this->assertQuery( 'INSERT INTO t (a) VALUES (999)' );
		$result = $this->assertQuery( 'SELECT a FROM t' );
		$this->assertEquals( array( (object) array( 'a' => '999' ) ), $result );

		// Foreign-key metadata is absent for inline references.
		$table_constraints = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $table_constraints );
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $referential_constraints );
		$key_column_usage = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't'" );
		$this->assertEquals( array(), $key_column_usage );

		// Single-column ALTER TABLE ADD also ignores inline REFERENCES.
		$this->assertQuery( 'CREATE TABLE t_alter (id INT)' );
		$this->assertQuery( 'ALTER TABLE t_alter ADD a INT REFERENCES p (id)' );
		$this->assertQuery( 'INSERT INTO t_alter (a) VALUES (999)' );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't_alter'" ) );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't_alter'" ) );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't_alter'" ) );

		// Parenthesized ALTER TABLE ADD (...) also ignores inline REFERENCES.
		$this->assertQuery( 'CREATE TABLE t_alter_paren (id INT)' );
		$this->assertQuery( 'ALTER TABLE t_alter_paren ADD (a INT REFERENCES p (id))' );
		$this->assertQuery( 'INSERT INTO t_alter_paren (a) VALUES (999)' );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't_alter_paren'" ) );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't_alter_paren'" ) );
		$this->assertEquals( array(), $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't_alter_paren'" ) );

		// Explicit table-level FOREIGN KEY constraint still rejects the insert.
		$this->assertQuery( 'CREATE TABLE t_explicit (id INT, a INT, FOREIGN KEY (a) REFERENCES p (id))' );
		$explicit_fk_meta = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't_explicit'" );
		$this->assertCount( 1, $explicit_fk_meta );

		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'INSERT INTO t_explicit (a) VALUES (999)' );
	}

	public function testInlineReferencesWithCheckConstraintRecordsCheckType(): void {
		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t (id INT, a INT CHECK (a > 0) REFERENCES p (id))' );

		// CHECK constraint t_chk_1 is recorded with CONSTRAINT_TYPE = 'CHECK' (not 'FOREIGN KEY').
		$table_constraints = $this->assertQuery( "SELECT constraint_name, constraint_type FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_NAME' => 't_chk_1',
					'CONSTRAINT_TYPE' => 'CHECK',
				),
			),
			$table_constraints
		);

		// No foreign key metadata is created in MySQL 8.4.
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $referential_constraints );

		$key_column_usage = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't'" );
		$this->assertEquals( array(), $key_column_usage );

		// The CHECK constraint is enforced while inline REFERENCES is ignored.
		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed' );
		$this->assertQuery( 'INSERT INTO t (a) VALUES (-5)' );
	}

	public function testInlineReferencesEnforcedInMySQL9(): void {
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array(
				'sqlite_pdo'    => $this->sqlite,
				'mysql_version' => 90000,
			)
		);

		$this->assertQuery( 'CREATE TABLE p (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE t (id INT, a INT REFERENCES p (id))' );

		// In MySQL 9.0+, inline REFERENCES generates foreign key metadata.
		$table_constraints = $this->assertQuery( "SELECT constraint_name, constraint_type FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertCount( 1, $table_constraints );
		$this->assertEquals( 't_ibfk_1', $table_constraints[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'FOREIGN KEY', $table_constraints[0]->CONSTRAINT_TYPE );

		$referential_constraints = $this->assertQuery( "SELECT constraint_name, referenced_table_name FROM information_schema.referential_constraints WHERE table_name = 't'" );
		$this->assertCount( 1, $referential_constraints );
		$this->assertEquals( 't_ibfk_1', $referential_constraints[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'p', $referential_constraints[0]->REFERENCED_TABLE_NAME );

		$key_column_usage = $this->assertQuery( "SELECT constraint_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage WHERE table_name = 't'" );
		$this->assertCount( 1, $key_column_usage );
		$this->assertEquals( 't_ibfk_1', $key_column_usage[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'a', $key_column_usage[0]->COLUMN_NAME );
		$this->assertEquals( 'p', $key_column_usage[0]->REFERENCED_TABLE_NAME );
		$this->assertEquals( 'id', $key_column_usage[0]->REFERENCED_COLUMN_NAME );

		// SHOW CREATE TABLE includes the foreign key constraint.
		$create_table = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'CONSTRAINT `t_ibfk_1` FOREIGN KEY (`a`) REFERENCES `p` (`id`)', $create_table[0]->{'Create Table'} );

		// Foreign key constraint is enforced in MySQL 9.0+.
		$this->expectException( 'WP_MySQL_On_SQLite_Exception' );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 FOREIGN KEY constraint failed' );
		$this->assertQuery( 'INSERT INTO t (a) VALUES (999)' );
	}

	public function testUpdateWithJoinedTables(): void {
		$sqlite_version = $this->engine->get_sqlite_version();
		if ( version_compare( $sqlite_version, '3.33.0', '<' ) ) {
			$this->markTestSkipped(
				sprintf( "SQLite version %s doesn't support UPDATE with FROM clause.", $sqlite_version )
			);
			return;
		}

		$this->assertQuery( 'CREATE TABLE t1 (id INT, comment TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t3 (id INT, name TEXT)' );

		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1), (2), (3)' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (1, "update")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (2, "do-not-update")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (3, "update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (1, "do-not-update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (2, "update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (3, "update")' );

		// Fully qualified column reference in SET.
		$this->assertQuery(
			"UPDATE t1, t2
			JOIN t3 ON t3.id = t1.id
			SET t1.id = 0
			WHERE t2.id = t1.id
			AND t2.name = 'update'
			AND t3.name = 'update'"
		);

		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertEquals(
			array(
				(object) array(
					'id'      => '1',
					'comment' => null,
				),
				(object) array(
					'id'      => '2',
					'comment' => null,
				),
				(object) array(
					'id'      => '0',
					'comment' => null,
				),
			),
			$result
		);

		// Unqualified column reference in SET.
		$this->assertQuery( 'UPDATE t1 SET id = 3 WHERE id = 0' );
		$this->assertQuery(
			"UPDATE t1, t2
			JOIN t3 ON t3.id = t1.id
			SET comment = 'updated'
			WHERE t2.id = t1.id
			AND t2.name = 'update'
			AND t3.name = 'update'"
		);

		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertEquals(
			array(
				(object) array(
					'id'      => '1',
					'comment' => null,
				),
				(object) array(
					'id'      => '2',
					'comment' => null,
				),
				(object) array(
					'id'      => '3',
					'comment' => 'updated',
				),
			),
			$result
		);
	}

	public function testUpdateWithJoinedTablesInNonStrictMode(): void {
		$sqlite_version = $this->engine->get_sqlite_version();
		if ( version_compare( $sqlite_version, '3.33.0', '<' ) ) {
			$this->markTestSkipped(
				sprintf( "SQLite version %s doesn't support UPDATE with FROM clause.", $sqlite_version )
			);
			return;
		}

		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t1 (id INT, comment TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t3 (id INT, name TEXT)' );

		$this->assertQuery( 'INSERT INTO t1 (id) VALUES (1), (2), (3)' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (1, "update")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (2, "do-not-update")' );
		$this->assertQuery( 'INSERT INTO t2 (id, name) VALUES (3, "update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (1, "do-not-update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (2, "update")' );
		$this->assertQuery( 'INSERT INTO t3 (id, name) VALUES (3, "update")' );

		// Fully qualified column reference in SET.
		$this->assertQuery(
			"UPDATE t1, t2
			JOIN t3 ON t3.id = t1.id
			SET t1.id = 0
			WHERE t2.id = t1.id
			AND t2.name = 'update'
			AND t3.name = 'update'"
		);

		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertEquals(
			array(
				(object) array(
					'id'      => '1',
					'comment' => null,
				),
				(object) array(
					'id'      => '2',
					'comment' => null,
				),
				(object) array(
					'id'      => '0',
					'comment' => null,
				),
			),
			$result
		);

		// Unqualified column reference in SET.
		$this->assertQuery( 'UPDATE t1 SET id = 3 WHERE id = 0' );
		$this->assertQuery(
			"UPDATE t1, t2
			JOIN t3 ON t3.id = t1.id
			SET comment = 'updated'
			WHERE t2.id = t1.id
			AND t2.name = 'update'
			AND t3.name = 'update'"
		);

		$result = $this->assertQuery( 'SELECT * FROM t1' );
		$this->assertEquals(
			array(
				(object) array(
					'id'      => '1',
					'comment' => null,
				),
				(object) array(
					'id'      => '2',
					'comment' => null,
				),
				(object) array(
					'id'      => '3',
					'comment' => 'updated',
				),
			),
			$result
		);
	}

	public function testUpdateWithJoinComplexQuery(): void {
		$sqlite_version = $this->engine->get_sqlite_version();
		if ( version_compare( $sqlite_version, '3.33.0', '<' ) ) {
			$this->markTestSkipped(
				sprintf( "SQLite version %s doesn't support UPDATE with FROM clause.", $sqlite_version )
			);
			return;
		}

		$this->assertQuery( "SET SESSION sql_mode = ''" );

		$default_date = '0000-00-00 00:00:00';
		$this->assertQuery(
			"CREATE TABLE wp_actionscheduler_actions (
				action_id bigint(20) unsigned NOT NULL auto_increment,
				status varchar(20) NOT NULL,
				scheduled_date_gmt datetime NULL default '{$default_date}',
				scheduled_date_local datetime NULL default '{$default_date}',
				priority tinyint unsigned NOT NULL default '10',
				attempts int(11) NOT NULL default '0',
				last_attempt_gmt datetime NULL default '{$default_date}',
				last_attempt_local datetime NULL default '{$default_date}',
				claim_id bigint(20) unsigned NOT NULL default '0',
				PRIMARY KEY  (action_id)
			)"
		);

		$this->assertQuery(
			"UPDATE wp_actionscheduler_actions t1
			JOIN (
				SELECT action_id
				FROM wp_actionscheduler_actions
				WHERE claim_id = 0 AND scheduled_date_gmt <= '2025-09-03 12:23:55' AND status = 'pending'
				ORDER BY priority ASC, attempts ASC, scheduled_date_gmt ASC, action_id ASC
				LIMIT 25
				FOR UPDATE
			) t2 ON t1.action_id = t2.action_id
			SET claim_id = 37, last_attempt_gmt = '2025-09-03 12:23:55', last_attempt_local = '2025-09-03 12:23:55'"
		);
	}

	public function testBinaryLiterals(): void {
		$result = $this->assertQuery( 'SELECT 0b0100000101111010' );
		$this->assertEquals( array( (object) array( '0b0100000101111010' => 'Az' ) ), $result );

		$result = $this->assertQuery( "SELECT b'0100000101111010'" );
		$this->assertEquals( array( (object) array( "b'0100000101111010'" => 'Az' ) ), $result );

		$result = $this->assertQuery( "SELECT B'0100000101111010'" );
		$this->assertEquals( array( (object) array( "B'0100000101111010'" => 'Az' ) ), $result );

		// Verify correct padding (0b1 === 0b01 === 0b001 ... === 0x00000001).
		$result = $this->assertQuery( 'SELECT 0b1' );
		$this->assertEquals( array( (object) array( '0b1' => pack( 'H*', '01' ) ) ), $result );

		$result = $this->assertQuery( 'SELECT 0b01' );
		$this->assertEquals( array( (object) array( '0b01' => pack( 'H*', '01' ) ) ), $result );

		$result = $this->assertQuery( 'SELECT 0b001' );
		$this->assertEquals( array( (object) array( '0b001' => pack( 'H*', '01' ) ) ), $result );

		$result = $this->assertQuery( 'SELECT 0b00000001' );
		$this->assertEquals( array( (object) array( '0b00000001' => pack( 'H*', '01' ) ) ), $result );

		$result = $this->assertQuery( 'SELECT 0b000000001' );
		$this->assertEquals( array( (object) array( '0b000000001' => pack( 'H*', '0001' ) ) ), $result );
	}

	/**
	 * @dataProvider hexadecimalLiterals
	 */
	public function testHexadecimalLiterals( string $literal, string $hex ): void {
		$result = $this->assertQuery( "SELECT $literal" );
		$this->assertEquals( array( (object) array( $literal => hex2bin( $hex ) ) ), $result );

		$result = $this->assertQuery( "SELECT HEX($literal) AS value" );
		$this->assertSame( $hex, $result[0]->value );
	}

	public static function hexadecimalLiterals(): array {
		return array(
			array( '0x0', '00' ),
			array( '0x1', '01' ),
			array( '0xF', '0F' ),
			array( '0x711', '0711' ),
			array( '0xaBc', '0ABC' ),
			array( '0x0711', '0711' ),
			array( '0x00711', '000711' ),
			array( '0x000711', '000711' ),
			array( '0x000', '0000' ),
			array( '0x123456789abcdef01', '0123456789ABCDEF01' ),
			array( '0x417a', '417A' ),
			array( "x'417a'", '417A' ),
			array( "X'417a'", '417A' ),
			array( "x''", '' ),
			array( "X''", '' ),
		);
	}

	public function testOddLengthHexadecimalLiteralsInWrites(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, title TEXT, name VARCHAR(200), data BLOB)' );
		$this->assertQuery( 'INSERT INTO t (id, title, name, data) VALUES (51701, 0x711, 0x711, 0x711)' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '51701',
					'title' => '0711',
					'name'  => '0711',
					'data'  => '0711',
				),
			),
			$this->assertQuery( 'SELECT id, HEX(title) AS title, HEX(name) AS name, HEX(data) AS data FROM t' )
		);

		$this->assertQuery( 'UPDATE t SET title = 0x00711, name = 0x00711, data = 0x00711 WHERE id = 51701' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '51701',
					'title' => '000711',
					'name'  => '000711',
					'data'  => '000711',
				),
			),
			$this->assertQuery( 'SELECT id, HEX(title) AS title, HEX(name) AS name, HEX(data) AS data FROM t' )
		);
	}

	/**
	 * @dataProvider oddLengthQuotedHexadecimalLiterals
	 */
	public function testOddLengthQuotedHexadecimalLiteralsAreRejected( string $literal ): void {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->assertQuery( "SELECT $literal" );
	}

	public static function oddLengthQuotedHexadecimalLiterals(): array {
		return array(
			array( "x'1'" ),
			array( "X'1'" ),
			array( "x'711'" ),
			array( "X'711'" ),
		);
	}

	public function testColumnInfo(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT,
				name TEXT,
				score DOUBLE,
				data BLOB,
				PRIMARY KEY (id),
				UNIQUE KEY (name(64))
			)'
		);

		$this->assertQuery( "INSERT INTO t VALUES (1, 'name', 1.1, B'01101001')" );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 4, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();
		$this->assertCount( 4, $column_info );

		$this->assertSame(
			array(
				'native_type'      => 'LONG',
				'pdo_type'         => PDO::PARAM_INT,
				'flags'            => array( 'not_null', 'primary_key' ),
				'table'            => 't',
				'name'             => 'id',
				'len'              => 11,
				'precision'        => 0,
				'sqlite:decl_type' => 'INT',

				// Additional MySQLi metadata.
				'mysqli:orgname'   => 'id',
				'mysqli:orgtable'  => 't',
				'mysqli:db'        => 'wp',
				'mysqli:charsetnr' => 63,
				'mysqli:flags'     => 0, // 53251 in MySQL.
				'mysqli:type'      => 3,
			),
			$column_info[0]
		);

		$this->assertSame(
			array(
				'native_type'      => 'BLOB',
				'pdo_type'         => PDO::PARAM_STR,
				'flags'            => array( 'unique_key', 'blob' ),
				'table'            => 't',
				'name'             => 'name',
				'len'              => 262140,
				'precision'        => 0,
				'sqlite:decl_type' => 'TEXT',

				// Additional MySQLi metadata.
				'mysqli:orgname'   => 'name',
				'mysqli:orgtable'  => 't',
				'mysqli:db'        => 'wp',
				'mysqli:charsetnr' => 255,
				'mysqli:flags'     => 0, // 16404 in MySQL.
				'mysqli:type'      => 252,
			),
			$column_info[1]
		);

		$this->assertSame(
			array(
				'native_type'      => 'DOUBLE',
				'pdo_type'         => PDO::PARAM_STR,
				'flags'            => array(),
				'table'            => 't',
				'name'             => 'score',
				'len'              => 22,
				'precision'        => 31,
				'sqlite:decl_type' => 'REAL',

				// Additional MySQLi metadata.
				'mysqli:orgname'   => 'score',
				'mysqli:orgtable'  => 't',
				'mysqli:db'        => 'wp',
				'mysqli:charsetnr' => 63,
				'mysqli:flags'     => 0, // 32768 in MySQL.
				'mysqli:type'      => 5,
			),
			$column_info[2]
		);

		$this->assertSame(
			array(
				'native_type'      => 'BLOB',
				'pdo_type'         => PDO::PARAM_STR,
				'flags'            => array( 'blob' ),
				'table'            => 't',
				'name'             => 'data',
				'len'              => 65535,
				'precision'        => 0,
				'sqlite:decl_type' => 'BLOB',

				// Additional MySQLi metadata.
				'mysqli:orgname'   => 'data',
				'mysqli:orgtable'  => 't',
				'mysqli:db'        => 'wp',
				'mysqli:charsetnr' => 63,
				'mysqli:flags'     => 0, // 144 in MySQL.
				'mysqli:type'      => 252,
			),
			$column_info[3]
		);
	}

	public function testColumnInfoWithConstraints(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT PRIMARY KEY,
				slug VARCHAR(255) UNIQUE,
				parent_id INT,
				CONSTRAINT parent_id_fk FOREIGN KEY (parent_id) REFERENCES t (id)
			)'
		);

		$this->assertQuery( 'INSERT INTO t VALUES (1, "slug", 1)' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 3, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'LONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null', 'primary_key' ),
					'table'            => 't',
					'name'             => 'id',
					'len'              => 11,
					'precision'        => 0,
					'sqlite:decl_type' => 'INT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'id',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 53251 in MySQL.
					'mysqli:type'      => 3,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'unique_key' ),
					'table'            => 't',
					'name'             => 'slug',
					'len'              => 1020,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'slug',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16388 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					// TODO: MySQL seems to automatically create indexes for foreign key columns.
					//       We should mirror this behavior to both information schema and SQLite.
					'native_type'      => 'LONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(), // Has "multiple_key" in MySQL.
					'table'            => 't',
					'name'             => 'parent_id',
					'len'              => 11,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'parent_id',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 49160 in MySQL.
					'mysqli:type'      => 3,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForIntegerDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_bit BIT,
				col_bool BOOL,
				col_tinyint TINYINT,
				col_smallint SMALLINT,
				col_mediumint MEDIUMINT,
				col_int INT,
				col_bigint BIGINT
			)'
		);

		$this->assertQuery( 'INSERT INTO t VALUES (0, 1, 2, 3, 4, 5, 6)' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 7, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'BIT',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_bit',
					'len'              => 1,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_bit',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32 in MySQL.
					'mysqli:type'      => 16,
				),
				array(
					'native_type'      => 'TINY',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_bool',
					'len'              => 1,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_bool',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 1,
				),
				array(
					'native_type'      => 'TINY',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_tinyint',
					'len'              => 4,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_tinyint',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 1,
				),
				array(
					'native_type'      => 'SHORT',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_smallint',
					'len'              => 6,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_smallint',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 2,
				),
				array(
					'native_type'      => 'INT24',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_mediumint',
					'len'              => 9,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_mediumint',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 9,
				),
				array(
					'native_type'      => 'LONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_int',
					'len'              => 11,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_int',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 3,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_bigint',
					'len'              => 20,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_bigint',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 8,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForUnsignedIntegerDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_tinyint_unsigned TINYINT UNSIGNED,
				col_smallint_unsigned SMALLINT UNSIGNED,
				col_mediumint_unsigned MEDIUMINT UNSIGNED,
				col_int_unsigned INT UNSIGNED,
				col_bigint_unsigned BIGINT UNSIGNED
			)'
		);

		$this->assertQuery( 'INSERT INTO t VALUES (1, 2, 3, 4, 5)' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 5, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'TINY',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_tinyint_unsigned',
					'len'              => 3,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_tinyint_unsigned',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32800 in MySQL.
					'mysqli:type'      => 1,
				),
				array(
					'native_type'      => 'SHORT',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_smallint_unsigned',
					'len'              => 5,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_smallint_unsigned',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32800 in MySQL.
					'mysqli:type'      => 2,
				),
				array(
					'native_type'      => 'INT24',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_mediumint_unsigned',
					'len'              => 8,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_mediumint_unsigned',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32800 in MySQL.
					'mysqli:type'      => 9,
				),
				array(
					'native_type'      => 'LONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_int_unsigned',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_int_unsigned',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32800 in MySQL.
					'mysqli:type'      => 3,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_bigint_unsigned',
					'len'              => 20,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_bigint_unsigned',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32800 in MySQL.
					'mysqli:type'      => 8,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForFloatingPointDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_float FLOAT,
				col_double DOUBLE,
				col_real REAL,
				col_decimal DECIMAL(10,2),
				col_dec DEC(10,2),
				col_fixed FIXED(10,2),
				col_numeric NUMERIC(10,2)
			)'
		);

		$this->assertQuery( 'INSERT INTO t VALUES (1.1, 2.2, 3.3, 4.4, 5.5, 6.6, 7.7)' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 7, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'FLOAT',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_float',
					'len'              => 12,
					'precision'        => 31,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_float',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 4,
				),
				array(
					'native_type'      => 'DOUBLE',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_double',
					'len'              => 22,
					'precision'        => 31,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_double',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 5,
				),
				array(
					'native_type'      => 'DOUBLE',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_real',
					'len'              => 22, // PDO reports 22 while MySQLi 12.
					'precision'        => 31,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_real',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 5, // 4 in MySQL.
				),
				array(
					'native_type'      => 'NEWDECIMAL',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_decimal',
					'len'              => 12,
					'precision'        => 2,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_decimal',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 246,
				),
				array(
					'native_type'      => 'NEWDECIMAL',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_dec',
					'len'              => 12,
					'precision'        => 2,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_dec',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 246,
				),
				array(
					'native_type'      => 'NEWDECIMAL',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_fixed',
					'len'              => 12,
					'precision'        => 2,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_fixed',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 246,
				),
				array(
					'native_type'      => 'NEWDECIMAL',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_numeric',
					'len'              => 12,
					'precision'        => 2,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_numeric',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 246,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForStringDataTypes(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				col_char CHAR(10),
				col_varchar VARCHAR(10),
				col_nchar NCHAR(10),
				col_nvarchar NVARCHAR(10),
				col_tinytext TINYTEXT,
				col_text TEXT,
				col_mediumtext MEDIUMTEXT,
				col_longtext LONGTEXT,
				col_enum ENUM('a', 'b', 'c'),
				col_set SET('a', 'b', 'c'),
				col_json JSON
			)"
		);

		$this->assertQuery( 'INSERT INTO t VALUES ("a", "b", "c", "d", "e", "f", "g", "h", "a", "b", "{}")' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 11, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_char',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_char',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_varchar',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_varchar',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_nchar',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_nchar',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_nvarchar',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_nvarchar',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_tinytext',
					'len'              => 1020,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_tinytext',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_text',
					'len'              => 262140,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_text',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_mediumtext',
					'len'              => 67108860,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_mediumtext',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_longtext',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_longtext',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_enum',
					'len'              => 4,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_enum',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 256 in MySQL.
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_set',
					'len'              => 20,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_set',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 2048 in MySQL.
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_json',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_json',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255, // 63 in MySQL.
					'mysqli:flags'     => 0,   // 144 in MySQL.
					'mysqli:type'      => 245,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForDateAndTimeDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_date DATE,
				col_time TIME,
				col_datetime DATETIME,
				col_timestamp TIMESTAMP,
				col_year YEAR
			)'
		);

		$this->assertQuery( 'INSERT INTO t VALUES ("2024-01-01", "12:00:00", "2024-01-01 12:00:00", "2024-01-01 12:00:00", 2024)' );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 5, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'DATE',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_date',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_date',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 10,
				),
				array(
					'native_type'      => 'TIME',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_time',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_time',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 11,
				),
				array(
					'native_type'      => 'DATETIME',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_datetime',
					'len'              => 19,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_datetime',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 12,
				),
				array(
					'native_type'      => 'TIMESTAMP',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_timestamp',
					'len'              => 19,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_timestamp',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 7,
				),
				array(
					'native_type'      => 'YEAR',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_year',
					'len'              => 4,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_year',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32864 in MySQL.
					'mysqli:type'      => 13,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForBinaryDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_binary BINARY(10),
				col_varbinary VARBINARY(10),
				col_tinyblob TINYBLOB,
				col_blob BLOB,
				col_mediumblob MEDIUMBLOB,
				col_longblob LONGBLOB
			)'
		);

		$this->assertQuery( "INSERT INTO t VALUES (B'01000001', B'01101001', B'10101010', B'01010101', B'10000000', B'11111111')" );

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 6, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'BLOB',          // STRING in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ), // No flags in MySQL.
					'table'            => 't',
					'name'             => 'col_binary',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_binary',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'BLOB',          // VAR_STRING in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ), // No flags in MySQL.
					'table'            => 't',
					'name'             => 'col_varbinary',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_varbinary',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_tinyblob',
					'len'              => 255,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_tinyblob',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_blob',
					'len'              => 65535,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_blob',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_mediumblob',
					'len'              => 16777215,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_mediumblob',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_longblob',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_longblob',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 252,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForSpatialDataTypes(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_geometry GEOMETRY,
				col_point POINT,
				col_linestring LINESTRING,
				col_polygon POLYGON,
				col_multipoint MULTIPOINT,
				col_multilinestring MULTILINESTRING,
				col_multipolygon MULTIPOLYGON,
				col_geomcollection GEOMCOLLECTION,
				col_geometrycollection GEOMETRYCOLLECTION
			)'
		);

		$this->assertQuery(
			"INSERT INTO t VALUES (
				'POINT(1 1)',
				'POINT(1 1)',
				'LINESTRING(0 0, 1 1)',
				'POLYGON((0 0, 1 0, 0 1, 0 0))',
				'MULTIPOINT(1 1, 2 2)',
				'MULTILINESTRING((0 0, 1 1), (2 2, 3 3))',
				'MULTIPOLYGON(((0 0, 1 0, 0 1, 0 0)))',
				'GEOMCOLLECTION(POINT(1 1), LINESTRING(0 0, 1 1))',
				'GEOMETRYCOLLECTION(POINT(1 1), LINESTRING(0 0, 1 1))'
			)"
		);

		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 9, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_geometry',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_geometry',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_point',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_point',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_linestring',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_linestring',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_polygon',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_polygon',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_multipoint',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_multipoint',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_multilinestring',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_multilinestring',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_multipolygon',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_multipolygon',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_geomcollection',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_geomcollection',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_geometrycollection',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_geometrycollection',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoForExpressions(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery(
			"SELECT
				NULL AS col_expr_1,
				TRUE AS col_expr_2,
				FALSE AS col_expr_3,
				1 AS col_expr_4,
				(1 + 1) AS col_expr_5,
				'abc' AS col_expr_6,
				COUNT(*) AS col_expr_7,
				SUM(id) AS col_expr_8,
				CONCAT('a', 'b') AS col_expr_9,
				YEAR('2025-01-01') AS col_expr_10,
				CAST('2024-01-01' AS DATE) AS col_expr_11,
				CAST(X'68656C6C6F' AS BINARY) AS col_expr_12,
				CAST('123' AS CHAR) AS col_expr_13,
				CAST(42 AS SIGNED) AS col_expr_14,
				COALESCE(NULL, 'fallback') AS col_expr_15,
				CASE WHEN id > 5 THEN 'yes' ELSE 'no' END AS col_expr_16,
				CASE WHEN id < 5 THEN 'string' ELSE 123 END AS col_expr_17,
				ABS(-7) AS col_expr_18,
				RAND() AS col_expr_19,
				(SELECT 1) AS col_expr_20
			FROM t"
		);
		$this->assertEquals( 20, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();

		$this->assertSame(
			array(
				array(
					'native_type'      => 'NULL',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => '',
					'name'             => 'col_expr_1',
					'len'              => 0,
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_1',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32896 in MySQL.
					'mysqli:type'      => 6,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_2',
					'len'              => 21, // 1 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_2',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_3',
					'len'              => 21, // 1 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_3',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_4',
					'len'              => 21, // 2 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_4',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_5',
					'len'              => 21, // 3 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_5',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_6',
					'len'              => 65535, // 12 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_6',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 1 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_7',
					'len'              => 21,
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_7',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32769 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'LONGLONG',     // NEWDECIMAL in MySQL.
					'pdo_type'         => PDO::PARAM_INT, // PARAM_STR in MySQL.
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_8',
					'len'              => 21,             // 33 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_8',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 8, // 246 in MySQL.
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_9',
					'len'              => 65535, // 8 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_9',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'LONGLONG',          // "YEAR" in MySQL.
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ), // Empty in MySQL.
					'table'            => '',
					'name'             => 'col_expr_10',
					'len'              => 21,                  // 4 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_10',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32928 in MySQL.
					'mysqli:type'      => 8, // 13 in MySQL.
				),
				array(
					// "CAST('2024-01-01' AS DATE)" seems to behave differently in SQLite.
					'native_type'      => 'VAR_STRING',        // "DATE" in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ), // Empty in MySQL.
					'table'            => '',
					'name'             => 'col_expr_11',
					'len'              => 65535,               // 10 in MySQL.
					'precision'        => 31,                  // 0 in MySQL.
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_11',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255, // 63 in MySQL.
					'mysqli:flags'     => 0,   // 128 in MySQL.
					'mysqli:type'      => 253, // 10 in MySQL.
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_12',
					'len'              => 65535, // 5 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_12',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255, // 63 in MySQL.
					'mysqli:flags'     => 0,   // 128 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_13',
					'len'              => 65535, // 12 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_13',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_14',
					'len'              => 21,
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_14',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_15',
					'len'              => 65535, // 32 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_15',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 1 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_16',
					'len'              => 65535, // 12 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_16',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 1 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_17',
					'len'              => 65535, // 24 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_17',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 1 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_18',
					'len'              => 21, // 2 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_18',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
				array(
					'native_type'      => 'DOUBLE',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_19',
					'len'              => 23,
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_19',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32769 in MySQL.
					'mysqli:type'      => 5,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_20',
					'len'              => 21, // 2 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_20',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32897 in MySQL.
					'mysqli:type'      => 8,
				),
			),
			$column_info
		);
	}

	public function testColumnInfoWithZeroRows(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				col_int INT,
				col_float FLOAT,
				col_char CHAR(10),
				col_varchar VARCHAR(10),
				col_text TEXT,
				col_json JSON,
				col_binary BINARY(10),
				col_varbinary VARBINARY(10),
				col_blob BLOB,
				col_date DATE,
				col_timestamp TIMESTAMP,
				col_geometry GEOMETRY
			)'
		);

		$this->assertQuery(
			"SELECT
				*,
				COUNT(*) AS col_expr_1,
				SUM(col_int) AS col_expr_2,
				CASE WHEN col_int > 5 THEN 'yes' ELSE 'no' END AS col_expr_3,
				CASE WHEN col_int < 5 THEN 'string' ELSE 123 END AS col_expr_4
			FROM t"
		);
		$this->assertEquals( 16, $this->last_statement->columnCount() );

		$column_info = $this->getLastColumnMeta();
		$this->assertCount( 16, $column_info );

		$this->assertSame(
			array(
				array(
					'native_type'      => 'LONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_int',
					'len'              => 11,
					'precision'        => 0,
					'sqlite:decl_type' => 'INTEGER',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_int',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 3,
				),
				array(
					'native_type'      => 'FLOAT',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_float',
					'len'              => 12,
					'precision'        => 31,
					'sqlite:decl_type' => 'REAL',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_float',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 32768 in MySQL.
					'mysqli:type'      => 4,
				),
				array(
					'native_type'      => 'STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_char',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_char',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_varchar',
					'len'              => 40,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_varchar',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_text',
					'len'              => 262140,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_text',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255,
					'mysqli:flags'     => 0, // 16 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'BLOB', // Missing in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_json',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_json',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255, // 63 in MySQL.
					'mysqli:flags'     => 0,   // 144 in MySQL.
					'mysqli:type'      => 245,
				),
				array(
					'native_type'      => 'BLOB', // STRING in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_binary',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_binary',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 254,
				),
				array(
					'native_type'      => 'BLOB', // VAR_STRING in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_varbinary',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_varbinary',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'BLOB',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_blob',
					'len'              => 65535,
					'precision'        => 0,
					'sqlite:decl_type' => 'BLOB',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_blob',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 252,
				),
				array(
					'native_type'      => 'DATE',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_date',
					'len'              => 10,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_date',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 10,
				),
				array(
					'native_type'      => 'TIMESTAMP',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => 't',
					'name'             => 'col_timestamp',
					'len'              => 19,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_timestamp',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 7,
				),
				array(
					'native_type'      => 'GEOMETRY',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'blob' ),
					'table'            => 't',
					'name'             => 'col_geometry',
					'len'              => 4294967295,
					'precision'        => 0,
					'sqlite:decl_type' => 'TEXT',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_geometry',
					'mysqli:orgtable'  => 't',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 144 in MySQL.
					'mysqli:type'      => 255,
				),
				array(
					'native_type'      => 'LONGLONG',
					'pdo_type'         => PDO::PARAM_INT,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_1',
					'len'              => 21,
					'precision'        => 0, // 32897 in MySQL.
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_1',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0,
					'mysqli:type'      => 8,
				),
				array(
					// For "SUM(*)" without rows, SQLite fails to provide a type.
					'native_type'      => 'NULL', // NEWDECIMAL in MySQL.
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array(),
					'table'            => '',
					'name'             => 'col_expr_2',
					'len'              => 0,      // 33 in MySQL.
					'precision'        => 0,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_2',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63,
					'mysqli:flags'     => 0, // 128 in MySQL.
					'mysqli:type'      => 6, // 246 in MySQL.
				),
				array(
					'native_type'      => 'VAR_STRING',
					'pdo_type'         => PDO::PARAM_STR,
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_3',
					'len'              => 65535, // 12 in MySQL.
					'precision'        => 31,
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_3',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 255, // 63 in MySQL.
					'mysqli:flags'     => 0,
					'mysqli:type'      => 253,
				),
				array(
					'native_type'      => 'LONGLONG',     // VAR_STRING in MySQL.
					'pdo_type'         => PDO::PARAM_INT, // PARAM_STR in MySQL.
					'flags'            => array( 'not_null' ),
					'table'            => '',
					'name'             => 'col_expr_4',
					'len'              => 21, // 24 in MySQL.
					'precision'        => 0,  // 31 in MySQL.
					'sqlite:decl_type' => '',

					// Additional MySQLi metadata.
					'mysqli:orgname'   => 'col_expr_4',
					'mysqli:orgtable'  => '',
					'mysqli:db'        => 'wp',
					'mysqli:charsetnr' => 63, // 255 in MySQL.
					'mysqli:flags'     => 0,  // 1 in MySQL.
					'mysqli:type'      => 8,  // 253 in MySQL.
				),
			),
			$column_info
		);
	}

	public function testColumnInfoWithZeroRowsPhpBug(): void {
		if ( PHP_VERSION_ID < 70300 ) {
			$this->markTestSkipped( 'Skipping due to PHP bug (#79664)' );
		}

		$this->assertQuery( 'CREATE TABLE t ( id INT )' );
		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals( 1, $this->last_statement->columnCount() );
		$column_info = $this->getLastColumnMeta();
		$this->assertCount( 1, $column_info );
		$this->assertSame(
			array(
				'native_type'      => 'LONG',
				'pdo_type'         => PDO::PARAM_INT,
				'flags'            => array(),
				'table'            => 't',
				'name'             => 'id',
				'len'              => 11,
				'precision'        => 0,
				'sqlite:decl_type' => 'INTEGER',

				// Additional MySQLi metadata.
				'mysqli:orgname'   => 'id',
				'mysqli:orgtable'  => 't',
				'mysqli:db'        => 'wp',
				'mysqli:charsetnr' => 63,
				'mysqli:flags'     => 0,
				'mysqli:type'      => 3,
			),
			$column_info[0]
		);
	}

	public function testCheckConstraints(): void {
		$this->assertQuery(
			"CREATE TABLE t (
				id INT NOT NULL CHECK (id > 0),
				name VARCHAR(255) NOT NULL CHECK (name != ''),
				score DOUBLE NOT NULL CHECK (score > 0 AND score < 100),
				data JSON CHECK (json_valid(data)),
				start_timestamp TIMESTAMP NOT NULL,
				end_timestamp TIMESTAMP NOT NULL,
				CONSTRAINT c1 CHECK (id < 10),
				CONSTRAINT c2 CHECK (start_timestamp < end_timestamp),
				CONSTRAINT c3 CHECK (length(data) < 20)
			)"
		);

		// Valid data.
		$this->assertQuery(
			"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
			VALUES (1, 'test', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"value\"}')
		"
		);

		// Invalid ID.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (0, 'test', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: t_chk_1',
			$exception->getMessage()
		);

		// Invalid name.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (1, '', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: t_chk_2',
			$exception->getMessage()
		);

		// Invalid score.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (1, 'test', 100, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: t_chk_3',
			$exception->getMessage()
		);

		// Invalid data.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (1, 'test', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', 'invalid JSON')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: t_chk_4',
			$exception->getMessage()
		);

		// Invalid c1.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (11, 'test', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: c1',
			$exception->getMessage()
		);

		// Invalid c2.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (1, 'test', 50, '2025-01-02 12:00:00', '2025-01-01 12:00:00', '{\"key\":\"value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: c2',
			$exception->getMessage()
		);

		// Invalid c3.
		$exception = null;
		try {
			$this->assertQuery(
				"INSERT INTO t (id, name, score, start_timestamp, end_timestamp, data)
				VALUES (1, 'test', 50, '2025-01-01 12:00:00', '2025-01-02 12:00:00', '{\"key\":\"a-very-long-value\"}')
			"
			);
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$exception = $e;
		}
		$this->assertNotNull( $exception );
		$this->assertSame(
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: c3',
			$exception->getMessage()
		);

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int NOT NULL,',
					'  `name` varchar(255) NOT NULL,',
					'  `score` double NOT NULL,',
					'  `data` json DEFAULT NULL,',
					'  `start_timestamp` timestamp NOT NULL,',
					'  `end_timestamp` timestamp NOT NULL,',

					// The of the check expressions below is not 100% matching MySQL,
					// because in MySQL the expressions are parsed and normalized.
					'  CONSTRAINT `c1` CHECK (id < 10),',
					'  CONSTRAINT `c2` CHECK (start_timestamp < end_timestamp),',
					'  CONSTRAINT `c3` CHECK (length(data)< 20),',
					'  CONSTRAINT `t_chk_1` CHECK (id > 0),',
					"  CONSTRAINT `t_chk_2` CHECK (name != ''),",
					'  CONSTRAINT `t_chk_3` CHECK (score > 0 AND score < 100),',
					'  CONSTRAINT `t_chk_4` CHECK (json_valid(data))',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);
	}

	public function testAlterTableAddCheckConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		// ADD CONSTRAINT syntax.
		$this->assertQuery( 'ALTER TABLE t ADD CONSTRAINT c CHECK (id > 0)' );

		// ADD CHECK syntax.
		$this->assertQuery( 'ALTER TABLE t ADD CHECK (id < 10)' );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$result = $this->last_result;
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  CONSTRAINT `c` CHECK (id > 0),',
					'  CONSTRAINT `t_chk_1` CHECK (id < 10)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		// Insert valid data.
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );

		// Insert invalid data.
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: c' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (0)' );
	}

	public function testAlterTableDropCheckConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, CONSTRAINT c1 CHECK (id > 0), CONSTRAINT c2 CHECK (id < 10))' );

		// DROP CONSTRAINT syntax.
		$this->assertQuery( 'ALTER TABLE t DROP CONSTRAINT c1' );

		// DROP CHECK syntax.
		$this->assertQuery( 'ALTER TABLE t DROP CHECK c2' );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$result = $this->last_result;
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		// Insert data that would violate the constraints.
		$this->assertQuery( 'INSERT INTO t (id) VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t (id) VALUES (100)' );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 2, $result );
	}

	public function testCheckConstraintNotEnforced(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, CONSTRAINT c CHECK (id > 0) NOT ENFORCED)' );

		// Insert data that would violate the constraints.
		$this->assertQuery( 'INSERT INTO t (id) VALUES (0)' );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$result = $this->last_result;
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int DEFAULT NULL,',
					'  CONSTRAINT `c` CHECK (id > 0) /*!80016 NOT ENFORCED */',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);
	}

	public function testDynamicDatabaseName(): void {
		// Create a setter for the private property "$db_name".
		$set_db_name = Closure::bind(
			function ( $name ) {
				$this->main_db_name = $name;
			},
			$this->engine,
			WP_MySQL_On_SQLite::class
		);

		// Default database name.
		$result = $this->assertQuery( 'SELECT schema_name FROM information_schema.schemata ORDER BY schema_name' );
		$this->assertEquals(
			array(
				(object) array( 'SCHEMA_NAME' => 'information_schema' ),
				(object) array( 'SCHEMA_NAME' => 'wp' ),
			),
			$result
		);

		// Change the database name.
		$set_db_name( 'wp_test_new' );
		$result = $this->assertQuery( 'SELECT schema_name FROM information_schema.schemata ORDER BY schema_name' );
		$this->assertEquals(
			array(
				(object) array( 'SCHEMA_NAME' => 'information_schema' ),
				(object) array( 'SCHEMA_NAME' => 'wp_test_new' ),
			),
			$result
		);

		// Ensure it works with table aliases.
		$result = $this->assertQuery( 'SELECT s.schema_name FROM information_schema.schemata AS s' );
		$this->assertEquals(
			array(
				(object) array( 'SCHEMA_NAME' => 'information_schema' ),
				(object) array( 'SCHEMA_NAME' => 'wp_test_new' ),
			),
			$result
		);
	}

	public function testDynamicDatabaseNameComplexScenario(): void {
		// Create a setter for the private property "$db_name".
		$set_db_name = Closure::bind(
			function ( $name ) {
				$this->main_db_name = $name;
			},
			$this->engine,
			WP_MySQL_On_SQLite::class
		);

		$this->assertQuery( 'CREATE TABLE t (id INT, db_name TEXT)' );
		$this->assertQuery( 'INSERT INTO t (id, db_name) VALUES (1, "wp")' );
		$this->assertQuery( 'INSERT INTO t (id, db_name) VALUES (2, "wp_test_new")' );
		$this->assertQuery( 'INSERT INTO t (id, db_name) VALUES (3, "other")' );

		$set_db_name( 'wp_test_new' );

		$result = $this->assertQuery(
			"SELECT sub.id, sub.table_schema, sub.table_name, sub.column_name
			FROM (
				SELECT * FROM information_schema.columns c
				JOIN t ON t.db_name = CONCAT(COALESCE(c.table_schema, 'default'), '')
				JOIN information_schema.schemata s ON s.schema_name = c.table_schema
				WHERE c.table_name = 't'
			) sub
			ORDER BY ordinal_position"
		);
		$this->assertEquals(
			array(
				(object) array(
					'id'           => '2',
					'TABLE_SCHEMA' => 'wp_test_new',
					'TABLE_NAME'   => 't',
					'COLUMN_NAME'  => 'id',
				),
				(object) array(
					'id'           => '2',
					'TABLE_SCHEMA' => 'wp_test_new',
					'TABLE_NAME'   => 't',
					'COLUMN_NAME'  => 'db_name',
				),
			),
			$result
		);
	}

	public function testDynamicDatabaseNameWithWildcards(): void {
		// Create a setter for the private property "$db_name".
		$set_db_name = Closure::bind(
			function ( $name ) {
				$this->main_db_name = $name;
			},
			$this->engine,
			WP_MySQL_On_SQLite::class
		);

		// Default database name.
		$result = $this->assertQuery(
			'SELECT * FROM information_schema.schemata s'
		);
		$this->assertEquals( 'information_schema', $result[0]->SCHEMA_NAME );
		$this->assertEquals( 'wp', $result[1]->SCHEMA_NAME );

		// Default database name.
		$set_db_name( 'wp_test_new' );
		$result = $this->assertQuery(
			'SELECT s.*
			FROM information_schema.schemata s
			LEFT JOIN information_schema.tables t ON t.table_schema = s.schema_name
			ORDER BY s.schema_name'
		);
		$this->assertEquals( 'information_schema', $result[0]->SCHEMA_NAME );
		$this->assertEquals( 'wp_test_new', $result[1]->SCHEMA_NAME );
	}

	public function testDynamicDatabaseNameWithUseStatement(): void {
		// Ensure "information_schema.tables" is empty.
		$this->assertQuery( 'DROP TABLE _options, _dates' );
		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 0, $result );

		// Create a "tables" table in the "wp" database.
		$this->assertQuery( 'CREATE TABLE tables (id INT)' );
		$this->assertQuery( 'INSERT INTO tables (id) VALUES (1), (2)' );

		// Now, unqualified "tables" refers to the "wp.tables".
		$result = $this->assertQuery( 'SELECT * FROM tables' );
		$this->assertCount( 2, $result );
		$this->assertEquals( array( (object) array( 'id' => '1' ), (object) array( 'id' => '2' ) ), $result );

		// Qualified references should work as well.
		$result = $this->assertQuery( 'SELECT * FROM wp.tables' );
		$this->assertCount( 2, $result );
		$this->assertEquals( array( (object) array( 'id' => '1' ), (object) array( 'id' => '2' ) ), $result );

		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'tables', $result[0]->TABLE_NAME );

		// Switch to the "information_schema" database.
		$this->assertQuery( 'USE information_schema' );

		// Now, unqualified "tables" refers to the "information_schema.tables".
		$result = $this->assertQuery( 'SELECT * FROM tables' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'tables', $result[0]->TABLE_NAME );

		// Qualified references should still work.
		$result = $this->assertQuery( 'SELECT * FROM wp.tables' );
		$this->assertCount( 2, $result );
		$this->assertEquals( array( (object) array( 'id' => '1' ), (object) array( 'id' => '2' ) ), $result );

		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'tables', $result[0]->TABLE_NAME );

		// Switch back to the "wp" database.
		$this->assertQuery( 'USE wp' );

		// Now, unqualified "tables" refers to the "wp.tables".
		$result = $this->assertQuery( 'SELECT * FROM tables' );
		$this->assertCount( 2, $result );
		$this->assertEquals( array( (object) array( 'id' => '1' ), (object) array( 'id' => '2' ) ), $result );

		// Qualified references should still work.
		$result = $this->assertQuery( 'SELECT * FROM wp.tables' );
		$this->assertCount( 2, $result );
		$this->assertEquals( array( (object) array( 'id' => '1' ), (object) array( 'id' => '2' ) ), $result );

		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'tables', $result[0]->TABLE_NAME );
	}

	public function testCastExpression(): void {
		$result = $this->assertQuery(
			"SELECT
				CAST('abc' AS BINARY) AS expr_1,
				CAST('abc' AS BINARY(2)) AS expr_2,
				CAST('abc' AS CHAR)  AS expr_3,
				CAST('abc' AS CHAR(2) CHARACTER SET utf8 BINARY)AS expr_4,
				CAST('abc' AS NCHAR)AS expr_5,
				CAST('abc' AS NATIONAL CHAR (2)) AS expr_6,
				CAST('-10' AS SIGNED) AS expr_7,
				CAST('-10' AS UNSIGNED INT) AS expr_8,
				CAST('2025-10-05 14:05:28' AS DATE) AS expr_9,
				CAST('2025-10-05 14:05:28' AS TIME) AS expr_10,
				CAST('2025-10-05 14:05:28' AS DATETIME) AS expr_11,
				CAST('123.456' AS DECIMAL(10,1)) AS expr_12,
				CAST('123.456' AS FLOAT) AS expr_13,
				CAST('123.456' AS REAL) AS expr_14,
				CAST('123.456' AS DOUBLE) AS expr_15,
				CAST('{\"name\":\"value\"}' AS JSON) AS expr_16
			"
		);

		$this->assertEquals(
			array(
				(object) array(
					'expr_1'  => 'abc',
					'expr_2'  => 'abc',                  // 'ab' In MySQL
					'expr_3'  => 'abc',
					'expr_4'  => 'abc',                 // 'ab' In MySQL
					'expr_5'  => 'abc',
					'expr_6'  => 'abc',                 // 'ab' In MySQL
					'expr_7'  => '-10',
					// @TODO: Emulate UNSIGNED cast. MySQL returns 18446744073709551606 (2^64 - 10).
					'expr_8'  => '-10',
					'expr_9'  => '2025-10-05 14:05:28', // 2025-10-05 in MySQL
					'expr_10' => '2025-10-05 14:05:28', // 14:05:28 in MySQL
					'expr_11' => '2025-10-05 14:05:28',
					'expr_12' => '123.456',             // 123.5 in MySQL
					'expr_13' => '123.456',
					'expr_14' => '123.456',
					'expr_15' => '123.456',
					'expr_16' => '{"name":"value"}',
				),
			),
			$result
		);
	}

	public function testConvertExpression(): void {
		// CONVERT(expr, type) should behave like CAST(expr AS type).
		$result = $this->assertQuery(
			"SELECT
				CONVERT('abc', BINARY) AS expr_1,
				CONVERT('abc', CHAR) AS expr_2,
				CONVERT('-10', SIGNED) AS expr_3,
				CONVERT('-10', UNSIGNED) AS expr_4,
				CONVERT('123.456', DECIMAL) AS expr_5,
				CONVERT('2025-10-05', DATE) AS expr_6
			"
		);

		$this->assertEquals(
			array(
				(object) array(
					'expr_1' => 'abc',
					'expr_2' => 'abc',
					'expr_3' => '-10',
					// @TODO: Emulate UNSIGNED cast. MySQL returns 18446744073709551606 (2^64 - 10).
					'expr_4' => '-10',
					'expr_5' => '123.456',
					'expr_6' => '2025-10-05',
				),
			),
			$result
		);
	}

	public function testConvertUsingExpression(): void {
		// CONVERT(expr USING charset) converts character set.
		// In SQLite, all text is UTF-8 — the conversion is a no-op.
		$result = $this->assertQuery(
			"SELECT
				CONVERT('Customer' USING utf8mb4) AS expr_1,
				CONVERT('test' USING utf8) AS expr_2,
				CONVERT('data' USING latin1) AS expr_3
			"
		);

		$this->assertEquals(
			array(
				(object) array(
					'expr_1' => 'Customer',
					'expr_2' => 'test',
					'expr_3' => 'data',
				),
			),
			$result
		);
	}

	public function testConvertUsingWithCollate(): void {
		$result = $this->assertQuery(
			"SELECT CONVERT('Customer' USING utf8mb4) COLLATE utf8mb4_bin AS val"
		);

		$this->assertEquals(
			array(
				(object) array( 'val' => 'Customer' ),
			),
			$result
		);
	}

	public function testConvertWithColumnReferences(): void {
		$this->assertQuery( 'CREATE TABLE t (val VARCHAR(255), num VARCHAR(255))' );
		$this->assertQuery( "INSERT INTO t (val, num) VALUES ('hello', '-42')" );

		$result = $this->assertQuery(
			'SELECT CONVERT(val, BINARY) AS v1, CONVERT(val USING utf8mb4) AS v2
			FROM t WHERE CONVERT(num, SIGNED) < 0 ORDER BY CONVERT(val USING utf8mb4)'
		);
		$this->assertEquals(
			array(
				(object) array(
					'v1' => 'hello',
					'v2' => 'hello',
				),
			),
			$result
		);
	}

	public function testInsertWithoutInto(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))' );

		// INSERT ... VALUES
		$this->assertQuery( "INSERT t (id, name) VALUES (1, 'a')" );

		// INSERT IGNORE
		$this->assertQuery( "INSERT IGNORE t (id, name) VALUES (1, 'a')" );

		// INSERT ... SET
		$this->assertQuery( "INSERT t SET id = 2, name = 'b'" );

		// INSERT IGNORE ... SET
		$this->assertQuery( "INSERT IGNORE t SET id = 2, name = 'b'" );

		// INSERT ... SELECT
		$this->assertQuery( "INSERT t (id, name) SELECT 3, 'c'" );

		// INSERT IGNORE ... SELECT
		$this->assertQuery( "INSERT IGNORE t (id, name) SELECT 3, 'c'" );

		$res = $this->assertQuery( 'SELECT * FROM t ORDER BY id' );
		$this->assertCount( 3, $res );
		$this->assertEquals( 'a', $res[0]->name );
		$this->assertEquals( 'b', $res[1]->name );
		$this->assertEquals( 'c', $res[2]->name );
	}

	public function testInsertIntoSetSyntax(): void {
		$this->assertQuery(
			'CREATE TABLE t (
			  id INT PRIMARY KEY AUTO_INCREMENT,
			  name VARCHAR(255) NOT NULL,
			  value TEXT
			)'
		);

		$this->assertQuery( "INSERT INTO t SET name = 'one'" );
		$this->assertQuery( "INSERT INTO t SET name = 'two', value = 'two-value'" );
		$this->assertQuery( "INSERT INTO t SET value = 'three-value', name = 'three'" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'name'  => 'one',
					'value' => null,
				),
				(object) array(
					'id'    => '2',
					'name'  => 'two',
					'value' => 'two-value',
				),
				(object) array(
					'id'    => '3',
					'name'  => 'three',
					'value' => 'three-value',
				),
			),
			$result
		);
	}

	public function testInsertIntoSetSyntaxInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		$this->assertQuery(
			'CREATE TABLE t (
			  id INT PRIMARY KEY AUTO_INCREMENT,
			  created_at DATETIME NOT NULL,
			  name VARCHAR(255) NOT NULL,
			  value TEXT,
			  score INT NOT NULL
			)'
		);

		$this->assertQuery( "INSERT INTO t SET name = 'one'" );
		$this->assertQuery( "INSERT INTO t SET name = 'two', value = 'two-value'" );
		$this->assertQuery( "INSERT INTO t SET value = 'three-value', name = 'three'" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'id'         => '1',
					'created_at' => '0000-00-00 00:00:00',
					'name'       => 'one',
					'value'      => null,
					'score'      => '0',
				),
				(object) array(
					'id'         => '2',
					'created_at' => '0000-00-00 00:00:00',
					'name'       => 'two',
					'value'      => 'two-value',
					'score'      => '0',
				),
				(object) array(
					'id'         => '3',
					'created_at' => '0000-00-00 00:00:00',
					'name'       => 'three',
					'value'      => 'three-value',
					'score'      => '0',
				),
			),
			$result
		);
	}

	public function testFullyQualifiedTableName(): void {
		// Ensure "information_schema.tables" is empty.
		$this->assertQuery( 'DROP TABLE _options, _dates' );
		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 0, $result );

		// Switch to the "information_schema" database.
		$this->assertQuery( 'USE information_schema' );

		// CREATE TABLE
		$this->assertQuery( 'CREATE TABLE wp.t (id INT PRIMARY KEY)' );
		$result = $this->assertQuery( 'SHOW TABLES FROM wp' );
		$this->assertCount( 1, $result );

		// INSERT
		$this->assertQuery( 'INSERT INTO wp.t (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM wp.t' );
		$this->assertEquals( array( (object) array( 'id' => '1' ) ), $result );

		// SELECT
		$result = $this->assertQuery( 'SELECT * FROM wp.t' );
		$this->assertEquals( array( (object) array( 'id' => '1' ) ), $result );

		// UPDATE
		$this->assertQuery( 'UPDATE wp.t SET id = 2' );
		$result = $this->assertQuery( 'SELECT * FROM wp.t' );
		$this->assertEquals( array( (object) array( 'id' => '2' ) ), $result );

		// DELETE
		$this->assertQuery( 'DELETE FROM wp.t' );
		$result = $this->assertQuery( 'SELECT * FROM wp.t' );
		$this->assertCount( 0, $result );

		// TRUNCATE TABLE
		$this->assertQuery( 'INSERT INTO wp.t (id) VALUES (1)' );
		$this->assertQuery( 'TRUNCATE TABLE wp.t' );
		$result = $this->assertQuery( 'SELECT * FROM wp.t' );
		$this->assertCount( 0, $result );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE wp.t' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t` (',
							'  `id` int NOT NULL,',
							'  PRIMARY KEY (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);

		// SHOW COLUMNS
		$result = $this->assertQuery( 'SHOW COLUMNS FROM wp.t' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$result
		);

		// SHOW COLUMNS with both qualified table name and "FROM database" clause.
		// In case both are present, the "FROM database" clause takes precedence.
		$result = $this->assertQuery( 'SHOW COLUMNS FROM information_schema.t FROM wp' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'NO',
					'Key'     => 'PRI',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$result
		);

		// SHOW INDEXES
		$result = $this->assertQuery( 'SHOW INDEXES FROM wp.t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );

		// SHOW INDEXES with both qualified table name and "FROM database" clause.
		// In case both are present, the "FROM database" clause takes precedence.
		$result = $this->assertQuery( 'SHOW INDEXES FROM information_schema.t FROM wp' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );

		// DESCRIBE
		$result = $this->assertQuery( 'DESCRIBE wp.t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'id', $result[0]->Field );
		$this->assertEquals( 'int', $result[0]->Type );
		$this->assertEquals( 'NO', $result[0]->Null );
		$this->assertEquals( 'PRI', $result[0]->Key );
		$this->assertEquals( null, $result[0]->Default );
		$this->assertEquals( '', $result[0]->Extra );

		// SHOW TABLES
		$result = $this->assertQuery( 'SHOW TABLES FROM wp' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 't', $result[0]->Tables_in_wp );

		// SHOW TABLE STATUS
		$result = $this->assertQuery( 'SHOW TABLE STATUS FROM wp' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 't', $result[0]->Name );

		// ALTER TABLE
		$this->assertQuery( 'ALTER TABLE wp.t ADD COLUMN name VARCHAR(255)' );
		$result = $this->assertQuery( 'SHOW COLUMNS FROM wp.t' );
		$this->assertCount( 2, $result );

		// CREATE INDEX
		$this->assertQuery( 'CREATE INDEX idx_name ON wp.t (name)' );
		$result = $this->assertQuery( 'SHOW INDEXES FROM wp.t' );
		$this->assertCount( 2, $result );
		$this->assertEquals( 'idx_name', $result[1]->Key_name );

		// DROP INDEX
		$this->assertQuery( 'DROP INDEX idx_name ON wp.t' );
		$result = $this->assertQuery( 'SHOW INDEXES FROM wp.t' );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'PRIMARY', $result[0]->Key_name );

		// LOCK TABLE
		$this->assertQuery( 'LOCK TABLES wp.t READ' );

		// UNLOCK TABLE
		$this->assertQuery( 'UNLOCK TABLES' );

		// ANALYZE TABLE
		$this->assertQuery( 'ANALYZE TABLE wp.t' );

		// CHECK TABLE
		$this->assertQuery( 'CHECK TABLE wp.t' );

		// OPTIMIZE TABLE
		$this->assertQuery( 'OPTIMIZE TABLE wp.t' );

		// REPAIR TABLE
		$this->assertQuery( 'REPAIR TABLE wp.t' );

		// DROP TABLE
		$this->assertQuery( 'DROP TABLE wp.t' );
		$result = $this->assertQuery( 'SHOW TABLES FROM wp' );
		$this->assertCount( 0, $result );
	}

	public function testQualifiedNamePartsStartingWithDigits(): void {
		$this->assertQuery( 'CREATE TABLE 1t (`1` INT, `1st` INT, `1e5` INT)' );
		$this->assertQuery( 'INSERT INTO 1t VALUES (1, 2, 3), (4, 5, 6)' );

		$result = $this->assertQuery( 'SELECT 1t.1, 1t.1st, 1t.1e5 FROM 1t WHERE 1t.1 = 4' );
		$this->assertEquals(
			array(
				(object) array(
					'1'   => '4',
					'1st' => '5',
					'1e5' => '6',
				),
			),
			$result
		);

		$result = $this->assertQuery( 'SELECT wp.1t.1st FROM wp.1t ORDER BY wp.1t.1 DESC' );
		$this->assertEquals(
			array( (object) array( '1st' => '5' ), (object) array( '1st' => '2' ) ),
			$result
		);
	}

	public function testReservedWordsAsQualifiers(): void {
		$this->assertQuery( 'CREATE TABLE `order` (id INT, `1` INT)' );
		$this->assertQuery( 'INSERT INTO `order` VALUES (7, 8), (9, 10)' );

		$result = $this->assertQuery( 'SELECT order.id, order.1 FROM `order` WHERE order.id = 7' );
		$this->assertEquals(
			array(
				(object) array(
					'id' => '7',
					'1'  => '8',
				),
			),
			$result
		);

		$result = $this->assertQuery( 'SELECT wp.order.1 FROM wp.`order` ORDER BY order.id DESC' );
		$this->assertEquals(
			array( (object) array( '1' => '10' ), (object) array( '1' => '8' ) ),
			$result
		);
	}

	public function testCheckConstraintsWithQualifiedNames(): void {
		// The stored check clauses are parsed again to create the SQLite table.
		$this->assertQuery( 'CREATE TABLE `order` (id INT, `1` INT, CHECK (order.id > 0), CHECK (wp.order.1 < 10))' );

		$result = $this->assertQuery( 'SHOW CREATE TABLE `order`' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `order` (',
					'  `id` int DEFAULT NULL,',
					'  `1` int DEFAULT NULL,',
					'  CONSTRAINT `order_chk_1` CHECK (order.id > 0),',
					'  CONSTRAINT `order_chk_2` CHECK (wp.order.1 < 10)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);

		$this->assertQuery( 'INSERT INTO `order` VALUES (1, 9)' );

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: order_chk_2' );
		$this->assertQuery( 'INSERT INTO `order` VALUES (1, 10)' );
	}

	public function testCheckConstraintsAndDefaultsWithSystemVariables(): void {
		// MySQL rejects variables in CHECK and DEFAULT expressions, but the driver
		// accepts them. ALTER TABLE parses the stored expressions again.
		$this->assertQuery( 'CREATE TABLE t (a INT DEFAULT (@@auto_increment_increment), b INT, CHECK (b < @@max_connections))' );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN c INT' );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `a` int DEFAULT (@@auto_increment_increment),',
					'  `b` int DEFAULT NULL,',
					'  `c` int DEFAULT NULL,',
					'  CONSTRAINT `t_chk_1` CHECK (b < @@max_connections)',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$result[0]->{'Create Table'}
		);
	}

	public function testWriteWithUsageOfInformationSchemaTables(): void {
		// Ensure "information_schema.tables" is empty.
		$this->assertQuery( 'DROP TABLE _options, _dates' );
		$result = $this->assertQuery( 'SELECT * FROM information_schema.tables' );
		$this->assertCount( 0, $result );

		// Create a table.
		$this->assertQuery( 'CREATE TABLE t (id INT, value VARCHAR(255))' );

		// INSERT with SELECT from information schema.
		$this->assertQuery( 'INSERT INTO t (id, value) SELECT 1, table_name FROM information_schema.tables' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 1, $result );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'value' => 't',
				),
			),
			$result
		);

		// INSERT with subselect from information schema.
		$this->assertQuery( 'INSERT INTO t (id, value) SELECT 2, table_name FROM (SELECT table_name FROM information_schema.tables)' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 2, $result );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'value' => 't',
				),
				(object) array(
					'id'    => '2',
					'value' => 't',
				),
			),
			$result
		);

		// INSERT with JOIN on information schema.
		$this->assertQuery(
			'INSERT INTO t (id, value)
			SELECT 3, it.table_name
			FROM information_schema.schemata s
			JOIN information_schema.tables it ON s.schema_name = it.table_schema'
		);
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertCount( 3, $result );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '1',
					'value' => 't',
				),
				(object) array(
					'id'    => '2',
					'value' => 't',
				),
				(object) array(
					'id'    => '3',
					'value' => 't',
				),
			),
			$result
		);

		// TODO: UPDATE with JOIN on information schema is not supported yet.

		// DELETE with JOIN on information schema.
		$this->assertQuery( 'UPDATE t SET value = "other" WHERE id > 1' );
		$this->assertQuery( 'DELETE t FROM t JOIN information_schema.tables it ON t.value = it.table_name' );
		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'id'    => '2',
					'value' => 'other',
				),
				(object) array(
					'id'    => '3',
					'value' => 'other',
				),
			),
			$result
		);
	}

	public function testNonEmptyColumnMeta(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		// SELECT
		$this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( 1, $this->last_statement->columnCount() );
		$this->assertSame( 'id', $this->last_statement->getColumnMeta( 0 )['name'] );

		// SHOW COLLATION
		$this->assertQuery( 'SHOW COLLATION' );
		$this->assertSame( 7, $this->last_statement->columnCount() );
		$this->assertSame( 'Collation', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Charset', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Id', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Default', $this->last_statement->getColumnMeta( 3 )['name'] );
		$this->assertSame( 'Compiled', $this->last_statement->getColumnMeta( 4 )['name'] );
		$this->assertSame( 'Sortlen', $this->last_statement->getColumnMeta( 5 )['name'] );
		$this->assertSame( 'Pad_attribute', $this->last_statement->getColumnMeta( 6 )['name'] );

		// SHOW DATABASES
		$this->assertQuery( 'SHOW DATABASES' );
		$this->assertSame( 1, $this->last_statement->columnCount() );
		$this->assertSame( 'Database', $this->last_statement->getColumnMeta( 0 )['name'] );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertSame( 2, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Create Table', $this->last_statement->getColumnMeta( 1 )['name'] );

		// SHOW TABLE STATUS
		$this->assertQuery( 'SHOW TABLE STATUS' );
		$this->assertSame( 18, $this->last_statement->columnCount() );
		$this->assertSame( 'Name', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Engine', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Version', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Row_format', $this->last_statement->getColumnMeta( 3 )['name'] );
		$this->assertSame( 'Rows', $this->last_statement->getColumnMeta( 4 )['name'] );
		$this->assertSame( 'Avg_row_length', $this->last_statement->getColumnMeta( 5 )['name'] );
		$this->assertSame( 'Data_length', $this->last_statement->getColumnMeta( 6 )['name'] );
		$this->assertSame( 'Max_data_length', $this->last_statement->getColumnMeta( 7 )['name'] );
		$this->assertSame( 'Index_length', $this->last_statement->getColumnMeta( 8 )['name'] );
		$this->assertSame( 'Data_free', $this->last_statement->getColumnMeta( 9 )['name'] );
		$this->assertSame( 'Auto_increment', $this->last_statement->getColumnMeta( 10 )['name'] );
		$this->assertSame( 'Create_time', $this->last_statement->getColumnMeta( 11 )['name'] );
		$this->assertSame( 'Update_time', $this->last_statement->getColumnMeta( 12 )['name'] );
		$this->assertSame( 'Check_time', $this->last_statement->getColumnMeta( 13 )['name'] );
		$this->assertSame( 'Collation', $this->last_statement->getColumnMeta( 14 )['name'] );
		$this->assertSame( 'Checksum', $this->last_statement->getColumnMeta( 15 )['name'] );
		$this->assertSame( 'Create_options', $this->last_statement->getColumnMeta( 16 )['name'] );
		$this->assertSame( 'Comment', $this->last_statement->getColumnMeta( 17 )['name'] );

		// SHOW TABLES
		$this->assertQuery( 'SHOW TABLES' );
		$this->assertSame( 1, $this->last_statement->columnCount() );
		$this->assertSame( 'Tables_in_wp', $this->last_statement->getColumnMeta( 0 )['name'] );

		// SHOW FULL TABLES
		$this->assertQuery( 'SHOW FULL TABLES' );
		$this->assertSame( 2, $this->last_statement->columnCount() );
		$this->assertSame( 'Tables_in_wp', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Table_type', $this->last_statement->getColumnMeta( 1 )['name'] );

		// SHOW COLUMNS
		$this->assertQuery( 'SHOW COLUMNS FROM t' );
		$this->assertSame( 6, $this->last_statement->columnCount() );
		$this->assertSame( 'Field', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Type', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Null', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Key', $this->last_statement->getColumnMeta( 3 )['name'] );
		$this->assertSame( 'Default', $this->last_statement->getColumnMeta( 4 )['name'] );
		$this->assertSame( 'Extra', $this->last_statement->getColumnMeta( 5 )['name'] );

		// SHOW INDEX
		$this->assertQuery( 'SHOW INDEX FROM t' );
		$this->assertSame( 15, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Non_unique', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Key_name', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Seq_in_index', $this->last_statement->getColumnMeta( 3 )['name'] );
		$this->assertSame( 'Column_name', $this->last_statement->getColumnMeta( 4 )['name'] );
		$this->assertSame( 'Collation', $this->last_statement->getColumnMeta( 5 )['name'] );
		$this->assertSame( 'Cardinality', $this->last_statement->getColumnMeta( 6 )['name'] );
		$this->assertSame( 'Sub_part', $this->last_statement->getColumnMeta( 7 )['name'] );
		$this->assertSame( 'Packed', $this->last_statement->getColumnMeta( 8 )['name'] );
		$this->assertSame( 'Null', $this->last_statement->getColumnMeta( 9 )['name'] );
		$this->assertSame( 'Index_type', $this->last_statement->getColumnMeta( 10 )['name'] );
		$this->assertSame( 'Comment', $this->last_statement->getColumnMeta( 11 )['name'] );
		$this->assertSame( 'Index_comment', $this->last_statement->getColumnMeta( 12 )['name'] );
		$this->assertSame( 'Visible', $this->last_statement->getColumnMeta( 13 )['name'] );
		$this->assertSame( 'Expression', $this->last_statement->getColumnMeta( 14 )['name'] );

		// SHOW GRANTS
		$this->assertQuery( 'SHOW GRANTS' );
		$this->assertSame( 1, $this->last_statement->columnCount() );
		$this->assertSame( 'Grants for root@%', $this->last_statement->getColumnMeta( 0 )['name'] );

		// SHOW VARIABLES
		$this->assertQuery( 'SHOW VARIABLES' );
		$this->assertSame( 2, $this->last_statement->columnCount() );
		$this->assertSame( 'Variable_name', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Value', $this->last_statement->getColumnMeta( 1 )['name'] );

		// DESCRIBE/EXPLAIN
		$this->assertQuery( 'DESCRIBE t' );
		$this->assertSame( 6, $this->last_statement->columnCount() );
		$this->assertSame( 'Field', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Type', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Null', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Key', $this->last_statement->getColumnMeta( 3 )['name'] );
		$this->assertSame( 'Default', $this->last_statement->getColumnMeta( 4 )['name'] );
		$this->assertSame( 'Extra', $this->last_statement->getColumnMeta( 5 )['name'] );

		// ANALYZE TABLE
		$this->assertQuery( 'ANALYZE TABLE t' );
		$this->assertSame( 4, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Op', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Msg_type', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Msg_text', $this->last_statement->getColumnMeta( 3 )['name'] );

		// CHECK TABLE
		$this->assertQuery( 'CHECK TABLE t' );
		$this->assertSame( 4, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Op', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Msg_type', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Msg_text', $this->last_statement->getColumnMeta( 3 )['name'] );

		// OPTIMIZE TABLE
		$this->assertQuery( 'OPTIMIZE TABLE t' );
		$this->assertSame( 4, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Op', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Msg_type', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Msg_text', $this->last_statement->getColumnMeta( 3 )['name'] );

		// REPAIR TABLE
		$this->assertQuery( 'REPAIR TABLE t' );
		$this->assertSame( 4, $this->last_statement->columnCount() );
		$this->assertSame( 'Table', $this->last_statement->getColumnMeta( 0 )['name'] );
		$this->assertSame( 'Op', $this->last_statement->getColumnMeta( 1 )['name'] );
		$this->assertSame( 'Msg_type', $this->last_statement->getColumnMeta( 2 )['name'] );
		$this->assertSame( 'Msg_text', $this->last_statement->getColumnMeta( 3 )['name'] );
	}

	public function testEmptyColumnMeta(): void {
		// CREATE TABLE
		$this->assertQuery( 'CREATE TABLE t (id INT)' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// INSERT
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// REPLACE
		$this->assertQuery( 'UPDATE t SET id = 1' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// DELETE
		$this->assertQuery( 'DELETE FROM t' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// TRUNCATE TABLE
		$this->assertQuery( 'TRUNCATE TABLE t' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// START TRANSACTION
		$this->assertQuery( 'START TRANSACTION' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// COMMIT
		$this->assertQuery( 'COMMIT' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// ROLLBACK
		$this->assertQuery( 'ROLLBACK' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// SAVEPOINT (savepoints exist only within a transaction).
		$this->assertQuery( 'START TRANSACTION' );
		$this->assertQuery( 'SAVEPOINT s1' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// ROLLBACK TO SAVEPOINT
		$this->assertQuery( 'ROLLBACK TO SAVEPOINT s1' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// RELEASE SAVEPOINT
		$this->assertQuery( 'RELEASE SAVEPOINT s1' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );
		$this->assertQuery( 'COMMIT' );

		// LOCK TABLE
		$this->assertQuery( 'LOCK TABLES t READ' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// UNLOCK TABLE
		$this->assertQuery( 'UNLOCK TABLES' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// ALTER TABLE
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN name VARCHAR(255)' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// CREATE INDEX
		$this->assertQuery( 'CREATE INDEX idx_name ON t (name)' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// DROP INDEX
		$this->assertQuery( 'DROP INDEX idx_name ON t' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// DROP TABLE
		$this->assertQuery( 'DROP TABLE t' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// USE
		$this->assertQuery( 'USE wp' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );

		// SET
		$this->assertQuery( 'SET @my_var = 1' );
		$this->assertSame( 0, $this->last_statement->columnCount() );
		$this->assertSame( array(), $this->getLastColumnMeta() );
	}

	public function testCastValuesOnInsert(): void {
		// INTEGER
		$this->assertQuery( 'CREATE TABLE t (value INT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2')" );
		$this->assertQuery( "INSERT INTO t VALUES ('3.0')" );

		$is_legacy_sqlite = version_compare( $this->engine->get_sqlite_version(), WP_MySQL_On_SQLite::MINIMUM_SQLITE_VERSION, '<' );
		if ( $is_legacy_sqlite ) {
			$this->assertQuery( "INSERT INTO t VALUES ('4.5')" );
			$this->assertQuery( 'INSERT INTO t VALUES (0x05)' );
			$this->assertQuery( "INSERT INTO t VALUES (x'06')" );
		} else {
			// TODO: These are supported in MySQL:
			$this->assertQueryError( "INSERT INTO t VALUES ('4.5')", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store REAL value in INTEGER column t.value' );
			$this->assertQueryError( 'INSERT INTO t VALUES (0x05)', 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in INTEGER column t.value' );
			$this->assertQueryError( "INSERT INTO t VALUES (x'06')", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in INTEGER column t.value' );
		}

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '1', $result[4]->value );
		$this->assertSame( '2', $result[5]->value );
		$this->assertSame( '3', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// FLOAT
		$this->assertQuery( 'CREATE TABLE t (value FLOAT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t VALUES (2.34)' );
		$this->assertQuery( "INSERT INTO t VALUES ('3.45')" );
		$this->assertQuery( 'INSERT INTO t VALUES (4)' );
		$this->assertQuery( "INSERT INTO t VALUES ('5')" );

		// TODO: These are supported in MySQL:
		if ( $is_legacy_sqlite ) {
			$this->assertQuery( 'INSERT INTO t VALUES (0x06)' );
			$this->assertQuery( "INSERT INTO t VALUES (x'07')" );
		} else {
			$this->assertQueryError( 'INSERT INTO t VALUES (0x06)', 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in REAL column t.value' );
			$this->assertQueryError( "INSERT INTO t VALUES (x'07')", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in REAL column t.value' );
		}

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[1]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $result[2]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[3]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $result[4]->value );
		$this->assertSame( '2.34', $result[5]->value );
		$this->assertSame( '3.45', $result[6]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '4.0' : '4', $result[7]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '5.0' : '5', $result[8]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// STRING
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123.456)' );
		$this->assertQuery( "INSERT INTO t VALUES ('a')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x62)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'63')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '123', $result[4]->value );
		$this->assertSame( '123.456', $result[5]->value );
		$this->assertSame( 'a', $result[6]->value );
		$this->assertSame( 'b', $result[7]->value );
		$this->assertSame( 'c', $result[8]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// BLOB
		$this->assertQuery( 'CREATE TABLE t (value BLOB)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123.456)' );
		$this->assertQuery( "INSERT INTO t VALUES ('a')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x62)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'63')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '123', $result[4]->value );
		$this->assertSame( '123.456', $result[5]->value );
		$this->assertSame( 'a', $result[6]->value );
		$this->assertSame( 'b', $result[7]->value );
		$this->assertSame( 'c', $result[8]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// DATE
		$this->assertQuery( 'CREATE TABLE t (value DATE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQueryError( 'INSERT INTO t VALUES (TRUE)', "Incorrect date value: '1'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (FALSE)', "Incorrect date value: '0'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (0)', "Incorrect date value: '0'" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '2025-10-23', $result[1]->value );
		$this->assertSame( '2025-10-23', $result[2]->value );
		$this->assertSame( '2025-10-23', $result[3]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// TIME
		$this->assertQuery( 'CREATE TABLE t (value TIME)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '12:00:00', $result[1]->value ); // TODO: 00:00:00 in MySQL
		$this->assertSame( '12:00:00', $result[2]->value ); // TODO: 00:00:01 in MySQL
		$this->assertSame( '12:00:00', $result[3]->value ); // TODO: 00:00:01 in MySQL
		$this->assertSame( '12:00:00', $result[4]->value ); // TODO: 00:01:23 in MySQL
		$this->assertSame( '18:30:00', $result[5]->value );
		$this->assertSame( '18:30:00', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// DATETIME
		$this->assertQuery( 'CREATE TABLE t (value DATETIME)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQueryError( 'INSERT INTO t VALUES (FALSE)', "Incorrect datetime value: '0'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (TRUE)', "Incorrect datetime value: '1'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (0)', "Incorrect datetime value: '0'" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '2025-10-23 00:00:00', $result[1]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[2]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[3]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// TIMESTAMP
		$this->assertQuery( 'CREATE TABLE t (value TIMESTAMP)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQueryError( 'INSERT INTO t VALUES (FALSE)', "Incorrect timestamp value: '0'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (TRUE)', "Incorrect timestamp value: '1'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (0)', "Incorrect timestamp value: '0'" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '2025-10-23 00:00:00', $result[1]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[2]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[3]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// YEAR
		$this->assertQuery( 'CREATE TABLE t (value YEAR)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t VALUES (50)' );
		$this->assertQuery( 'INSERT INTO t VALUES (70)' );
		$this->assertQuery( 'INSERT INTO t VALUES (99)' );
		$this->assertQueryError( 'INSERT INTO t VALUES (-1)', "Out of range value: '-1'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (1900)', "Out of range value: '1900'" );
		$this->assertQueryError( 'INSERT INTO t VALUES (2156)', "Out of range value: '2156'" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0000', $result[1]->value );
		$this->assertSame( '2001', $result[2]->value );
		$this->assertSame( '2025', $result[3]->value );
		$this->assertSame( '2025', $result[4]->value );
		$this->assertSame( '2025', $result[5]->value );
		$this->assertSame( '2025', $result[6]->value );
		$this->assertSame( '2001', $result[7]->value );
		$this->assertSame( '2050', $result[8]->value );
		$this->assertSame( '1970', $result[9]->value );
		$this->assertSame( '1999', $result[10]->value );
		$this->assertQuery( 'DROP TABLE t' );
	}

	public function testCastValuesOnInsertInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// INTEGER
		$this->assertQuery( 'CREATE TABLE t (value INT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2')" );
		$this->assertQuery( "INSERT INTO t VALUES ('3.0')" );
		$this->assertQuery( "INSERT INTO t VALUES ('4.5')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x05)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'06')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '1', $result[4]->value );
		$this->assertSame( '2', $result[5]->value );
		$this->assertSame( '3', $result[6]->value );
		$this->assertSame( '4', $result[7]->value ); // TODO: 5 in MySQL
		$this->assertSame( '0', $result[8]->value ); // TODO: 5 in MySQL
		$this->assertSame( '0', $result[9]->value ); // TODO: 6 in MySQL
		$this->assertQuery( 'DROP TABLE t' );

		// FLOAT
		$this->assertQuery( 'CREATE TABLE t (value FLOAT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t VALUES (2.34)' );
		$this->assertQuery( "INSERT INTO t VALUES ('3.45')" );
		$this->assertQuery( 'INSERT INTO t VALUES (4)' );
		$this->assertQuery( "INSERT INTO t VALUES ('5')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x06)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'07')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[1]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $result[2]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[3]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $result[4]->value );
		$this->assertSame( '2.34', $result[5]->value );
		$this->assertSame( '3.45', $result[6]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '4.0' : '4', $result[7]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '5.0' : '5', $result[8]->value );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[9]->value );  // TODO: 6 in MySQL
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $result[10]->value ); // TODO: 7 in MySQL
		$this->assertQuery( 'DROP TABLE t' );

		// STRING
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123.456)' );
		$this->assertQuery( "INSERT INTO t VALUES ('a')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x62)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'63')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '123', $result[4]->value );
		$this->assertSame( '123.456', $result[5]->value );
		$this->assertSame( 'a', $result[6]->value );
		$this->assertSame( 'b', $result[7]->value );
		$this->assertSame( 'c', $result[8]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// BLOB
		$this->assertQuery( 'CREATE TABLE t (value BLOB)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123.456)' );
		$this->assertQuery( "INSERT INTO t VALUES ('a')" );
		$this->assertQuery( 'INSERT INTO t VALUES (0x62)' );
		$this->assertQuery( "INSERT INTO t VALUES (x'63')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0', $result[1]->value );
		$this->assertSame( '1', $result[2]->value );
		$this->assertSame( '0', $result[3]->value );
		$this->assertSame( '123', $result[4]->value );
		$this->assertSame( '123.456', $result[5]->value );
		$this->assertSame( 'a', $result[6]->value );
		$this->assertSame( 'b', $result[7]->value );
		$this->assertSame( 'c', $result[8]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// DATE
		$this->assertQuery( 'CREATE TABLE t (value DATE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0000-00-00', $result[1]->value );
		$this->assertSame( '0000-00-00', $result[2]->value );
		$this->assertSame( '0000-00-00', $result[3]->value );
		$this->assertSame( '2025-10-23', $result[4]->value );
		$this->assertSame( '2025-10-23', $result[5]->value );
		$this->assertSame( '2025-10-23', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// TIME
		$this->assertQuery( 'CREATE TABLE t (value TIME)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '12:00:00', $result[1]->value ); // TODO: 00:00:00 in MySQL
		$this->assertSame( '12:00:00', $result[2]->value ); // TODO: 00:00:01 in MySQL
		$this->assertSame( '12:00:00', $result[3]->value ); // TODO: 00:00:00 in MySQL
		$this->assertSame( '12:00:00', $result[4]->value ); // TODO: 00:01:23 in MySQL
		$this->assertSame( '18:30:00', $result[5]->value );
		$this->assertSame( '18:30:00', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// DATETIME
		$this->assertQuery( 'CREATE TABLE t (value DATETIME)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[1]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[2]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[3]->value );
		$this->assertSame( '2025-10-23 00:00:00', $result[4]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[5]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// TIMESTAMP
		$this->assertQuery( 'CREATE TABLE t (value TIMESTAMP)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (0)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[1]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[2]->value );
		$this->assertSame( '0000-00-00 00:00:00', $result[3]->value );
		$this->assertSame( '2025-10-23 00:00:00', $result[4]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[5]->value );
		$this->assertSame( '2025-10-23 18:30:00', $result[6]->value );
		$this->assertQuery( 'DROP TABLE t' );

		// YEAR
		$this->assertQuery( 'CREATE TABLE t (value YEAR)' );
		$this->assertQuery( 'INSERT INTO t VALUES (NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (FALSE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (TRUE)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00')" );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-10-23 18:30:00.123456')" );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );
		$this->assertQuery( 'INSERT INTO t VALUES (50)' );
		$this->assertQuery( 'INSERT INTO t VALUES (70)' );
		$this->assertQuery( 'INSERT INTO t VALUES (99)' );
		$this->assertQuery( 'INSERT INTO t VALUES (-1)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1900)' );
		$this->assertQuery( 'INSERT INTO t VALUES (2156)' );

		$result = $this->assertQuery( 'SELECT * FROM t' );
		$this->assertSame( null, $result[0]->value );
		$this->assertSame( '0000', $result[1]->value );
		$this->assertSame( '2001', $result[2]->value );
		$this->assertSame( '2025', $result[3]->value );
		$this->assertSame( '2025', $result[4]->value );
		$this->assertSame( '2025', $result[5]->value );
		$this->assertSame( '2025', $result[6]->value );
		$this->assertSame( '2001', $result[7]->value );
		$this->assertSame( '2050', $result[8]->value );
		$this->assertSame( '1970', $result[9]->value );
		$this->assertSame( '1999', $result[10]->value );
		$this->assertSame( '0000', $result[11]->value );
		$this->assertSame( '0000', $result[12]->value );
		$this->assertSame( '0000', $result[13]->value );
		$this->assertQuery( 'DROP TABLE t' );
	}

	public function testCastNotNullValuesOnInsert(): void {
		$this->assertQuery( 'CREATE TABLE t (value INT NOT NULL)' );

		// Strict mode:
		$this->assertQueryError( 'INSERT INTO t VALUES (NULL)', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQueryError( 'INSERT INTO t SET value = NULL', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQueryError( 'INSERT INTO t SELECT NULL', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQueryError( 'INSERT INTO t VALUES ((SELECT NULL))', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );

		// Non-strict mode:
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQueryError( 'INSERT INTO t VALUES (NULL)', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQueryError( 'INSERT INTO t SET value = NULL', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQuery( 'INSERT INTO t SELECT NULL' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );
		$this->assertQueryError( 'INSERT INTO t VALUES ((SELECT NULL))', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
	}

	public function testCastNotNullValuesOnUpdate(): void {
		$this->assertQuery( 'CREATE TABLE t (value INT NOT NULL)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		// Strict mode:
		$this->assertQueryError( 'UPDATE t SET value = NULL', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );
		$this->assertQueryError( 'UPDATE t SET value = (SELECT NULL)', 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.value' );

		// Non-strict mode:
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = (SELECT NULL)' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );
		$this->assertQuery( 'DROP TABLE t' );
	}

	public function testCastValuesOnDuplicateKeyUpdate(): void {
		$this->assertQuery( 'CREATE TABLE t (value TEXT UNIQUE)' );
		$this->assertQuery( "INSERT INTO t VALUES ('test')" );

		// Ensure that type casting is applied to ON DUPLICATE KEY UPDATE clause.
		$this->assertQuery( "INSERT INTO t VALUES ('test') ON DUPLICATE KEY UPDATE value = 0x61" );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT * FROM t' )[0]->value );
	}

	public function testCastValuesOnDuplicateKeyUpdateInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t (value INT UNIQUE)' );
		$this->assertQuery( 'INSERT INTO t VALUES (123)' );

		// Ensure that type casting is applied to ON DUPLICATE KEY UPDATE clause.
		$this->assertQuery( "INSERT INTO t VALUES (123) ON DUPLICATE KEY UPDATE value = 'test'" );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );
	}

	public function testCastValuesOnUpdate(): void {
		// INTEGER
		$this->assertQuery( 'CREATE TABLE t (value INT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2'" );
		$this->assertSame( '2', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '3.0'" );
		$this->assertSame( '3', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$is_legacy_sqlite = version_compare( $this->engine->get_sqlite_version(), WP_MySQL_On_SQLite::MINIMUM_SQLITE_VERSION, '<' );
		if ( $is_legacy_sqlite ) {
			$this->assertQuery( "UPDATE t SET value = '4.5'" );
			$this->assertQuery( 'UPDATE t SET value = 0x05' );
			$this->assertQuery( "UPDATE t SET value = x'06'" );
		} else {
			// TODO: These are supported in MySQL:
			$this->assertQueryError( "UPDATE t SET value = '4.5'", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store REAL value in INTEGER column t.value' );
			$this->assertQueryError( 'UPDATE t SET value = 0x05', 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in INTEGER column t.value' );
			$this->assertQueryError( "UPDATE t SET value = x'06'", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in INTEGER column t.value' );
		}

		$this->assertQuery( 'DROP TABLE t' );

		// FLOAT
		$this->assertQuery( 'CREATE TABLE t (value FLOAT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1.0)' );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 2.34' );
		$this->assertSame( '2.34', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '3.45'" );
		$this->assertSame( '3.45', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 4' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '4.0' : '4', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '5'" );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '5.0' : '5', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		// TODO: These are supported in MySQL:
		if ( $is_legacy_sqlite ) {
			$this->assertQuery( 'UPDATE t SET value = 0x06' );
			$this->assertQuery( "UPDATE t SET value = x'07'" );
		} else {
			$this->assertQueryError( 'UPDATE t SET value = 0x06', 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in REAL column t.value' );
			$this->assertQueryError( "UPDATE t SET value = x'07'", 'SQLSTATE[23000]: Integrity constraint violation: 19 cannot store BLOB value in REAL column t.value' );
		}

		$this->assertQuery( 'DROP TABLE t' );

		// STRING
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );
		$this->assertQuery( "INSERT INTO t VALUES ('')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '123', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123.456' );
		$this->assertSame( '123.456', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = 'a'" );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0x62' );
		$this->assertSame( 'b', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = x'63'" );
		$this->assertSame( 'c', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// BLOB
		$this->assertQuery( 'CREATE TABLE t (value BLOB)' );
		$this->assertQuery( "INSERT INTO t VALUES ('')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '123', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123.456' );
		$this->assertSame( '123.456', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = 'a'" );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0x62' );
		$this->assertSame( 'b', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = x'63'" );
		$this->assertSame( 'c', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// DATE
		$this->assertQuery( 'CREATE TABLE t (value DATE)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQueryError( 'UPDATE t SET value = TRUE', "Incorrect date value: '1'" );
		$this->assertQueryError( 'UPDATE t SET value = FALSE', "Incorrect date value: '0'" );
		$this->assertQueryError( 'UPDATE t SET value = 0', "Incorrect date value: '0'" );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// TIME
		$this->assertQuery( 'CREATE TABLE t (value TIME)' );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:00 in MySQL

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:01 in MySQL

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:00 in MySQL

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:01:23 in MySQL

		$this->assertQuery( "UPDATE t SET value = '18:30:00'" );
		$this->assertSame( '18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '18:30:00.123456'" );
		$this->assertSame( '18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// DATETIME
		$this->assertQuery( 'CREATE TABLE t (value DATETIME)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQueryError( 'UPDATE t SET value = TRUE', "Incorrect datetime value: '1'" );
		$this->assertQueryError( 'UPDATE t SET value = FALSE', "Incorrect datetime value: '0'" );
		$this->assertQueryError( 'UPDATE t SET value = 0', "Incorrect datetime value: '0'" );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// TIMESTAMP
		$this->assertQuery( 'CREATE TABLE t (value TIMESTAMP)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQueryError( 'UPDATE t SET value = TRUE', "Incorrect timestamp value: '1'" );
		$this->assertQueryError( 'UPDATE t SET value = FALSE', "Incorrect timestamp value: '0'" );
		$this->assertQueryError( 'UPDATE t SET value = 0', "Incorrect timestamp value: '0'" );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// YEAR
		$this->assertQuery( 'CREATE TABLE t (value YEAR)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0000', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '2001', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( '2001', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 50' );
		$this->assertSame( '2050', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 70' );
		$this->assertSame( '1970', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 99' );
		$this->assertSame( '1999', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQueryError( 'UPDATE t SET value = -1', "Out of range value: '-1'" );
		$this->assertQueryError( 'UPDATE t SET value = 1900', "Out of range value: '1900'" );
		$this->assertQueryError( 'UPDATE t SET value = 2156', "Out of range value: '2156'" );

		$this->assertQuery( 'DROP TABLE t' );
	}

	public function testCastValuesOnUpdateInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );

		// INTEGER
		$this->assertQuery( 'CREATE TABLE t (value INT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1)' );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2'" );
		$this->assertSame( '2', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '3.0'" );
		$this->assertSame( '3', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '4.5'" );
		$this->assertSame( '4', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 5 in MySQL

		$this->assertQuery( 'UPDATE t SET value = 0x05' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 5 in MySQL

		$this->assertQuery( "UPDATE t SET value = x'06'" );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 6 in MySQL

		$this->assertQuery( 'DROP TABLE t' );

		// FLOAT
		$this->assertQuery( 'CREATE TABLE t (value FLOAT)' );
		$this->assertQuery( 'INSERT INTO t VALUES (1.0)' );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '1.0' : '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 2.34' );
		$this->assertSame( '2.34', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '3.45'" );
		$this->assertSame( '3.45', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 4' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '4.0' : '4', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '5'" );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '5.0' : '5', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0x06' );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 6 in MySQL

		$this->assertQuery( "UPDATE t SET value = x'07'" );
		$this->assertSame( PHP_VERSION_ID < 80100 ? '0.0' : '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 7 in MySQL

		$this->assertQuery( 'DROP TABLE t' );

		// STRING
		$this->assertQuery( 'CREATE TABLE t (value TEXT)' );
		$this->assertQuery( "INSERT INTO t VALUES ('')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '123', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123.456' );
		$this->assertSame( '123.456', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = 'a'" );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0x62' );
		$this->assertSame( 'b', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = x'63'" );
		$this->assertSame( 'c', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// BLOB
		$this->assertQuery( 'CREATE TABLE t (value BLOB)' );
		$this->assertQuery( "INSERT INTO t VALUES ('')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '1', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '123', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 123.456' );
		$this->assertSame( '123.456', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = 'a'" );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0x62' );
		$this->assertSame( 'b', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = x'63'" );
		$this->assertSame( 'c', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// DATE
		$this->assertQuery( 'CREATE TABLE t (value DATE)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '0000-00-00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0000-00-00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0000-00-00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// TIME
		$this->assertQuery( 'CREATE TABLE t (value TIME)' );
		$this->assertQuery( "INSERT INTO t VALUES ('18:30:00')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:00 in MySQL

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:01 in MySQL

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:00:00 in MySQL

		$this->assertQuery( 'UPDATE t SET value = 123' );
		$this->assertSame( '12:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value ); // TODO: 00:01:23 in MySQL

		$this->assertQuery( "UPDATE t SET value = '18:30:00'" );
		$this->assertSame( '18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '18:30:00.123456'" );
		$this->assertSame( '18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// DATETIME
		$this->assertQuery( 'CREATE TABLE t (value DATETIME)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// TIMESTAMP
		$this->assertQuery( 'CREATE TABLE t (value TIMESTAMP)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025-01-01')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 0' );
		$this->assertSame( '0000-00-00 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025-10-23 00:00:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025-10-23 18:30:00', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );

		// YEAR
		$this->assertQuery( 'CREATE TABLE t (value YEAR)' );
		$this->assertQuery( "INSERT INTO t VALUES ('2025')" );

		$this->assertQuery( 'UPDATE t SET value = NULL' );
		$this->assertSame( null, $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = FALSE' );
		$this->assertSame( '0000', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = TRUE' );
		$this->assertSame( '2001', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( "UPDATE t SET value = '2025-10-23 18:30:00.123456'" );
		$this->assertSame( '2025', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1' );
		$this->assertSame( '2001', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 50' );
		$this->assertSame( '2050', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 70' );
		$this->assertSame( '1970', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 99' );
		$this->assertSame( '1999', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = -1' );
		$this->assertSame( '0000', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 1900' );
		$this->assertSame( '0000', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'UPDATE t SET value = 2156' );
		$this->assertSame( '0000', $this->assertQuery( 'SELECT * FROM t' )[0]->value );

		$this->assertQuery( 'DROP TABLE t' );
	}

	public function testInsertErrors(): void {
		$this->assertQuery( 'CREATE TABLE t (value INT)' );

		// Missing table.
		$this->assertQueryError(
			'INSERT INTO missing_table VALUES (1)',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'missing_table' doesn't exist"
		);

		// Missing column.
		$this->assertQueryError(
			'INSERT INTO t (missing_column) VALUES (1)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Missing column after an existing one.
		$this->assertQueryError(
			'INSERT INTO t (value, missing_column) VALUES (1, 2)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Multiple missing columns. The first one is reported.
		$this->assertQueryError(
			'INSERT INTO t (value, missing_b, missing_a) VALUES (1, 2, 3)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_b' in 'field list'"
		);

		// Missing column in the SET form.
		$this->assertQueryError(
			'INSERT INTO t SET value = 1, missing_column = 2',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Missing column in REPLACE.
		$this->assertQueryError(
			'REPLACE INTO t (value, missing_column) VALUES (1, 2)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);
	}

	public function testInsertErrorsInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t (value INT)' );

		// Missing table.
		$this->assertQueryError(
			'INSERT INTO missing_table VALUES (1)',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'missing_table' doesn't exist"
		);

		// Missing column.
		$this->assertQueryError(
			'INSERT INTO t (missing_column) VALUES (1)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Missing column after an existing one.
		$this->assertQueryError(
			'INSERT INTO t (value, missing_column) VALUES (1, 2)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Multiple missing columns. The first one is reported.
		$this->assertQueryError(
			'INSERT INTO t (value, missing_b, missing_a) VALUES (1, 2, 3)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_b' in 'field list'"
		);

		// Missing column in the SET form.
		$this->assertQueryError(
			'INSERT INTO t SET value = 1, missing_column = 2',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);

		// Missing column in REPLACE.
		$this->assertQueryError(
			'REPLACE INTO t (value, missing_column) VALUES (1, 2)',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);
	}

	public function testUpdateErrors(): void {
		$this->assertQuery( 'CREATE TABLE t (value INT)' );

		// Missing table.
		$this->assertQueryError(
			'UPDATE missing_table SET value = 1',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'missing_table' doesn't exist"
		);

		// Missing column.
		$this->assertQueryError(
			'UPDATE t SET missing_column = 1',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);
	}

	public function testUpdateErrorsInNonStrictMode(): void {
		$this->assertQuery( "SET SESSION sql_mode = ''" );
		$this->assertQuery( 'CREATE TABLE t (value INT)' );

		// Missing table.
		$this->assertQueryError(
			'UPDATE missing_table SET value = 1',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'missing_table' doesn't exist"
		);

		// Missing column.
		$this->assertQueryError(
			'UPDATE t SET missing_column = 1',
			"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'"
		);
	}

	/**
	 * @dataProvider ifFunctionConditions
	 */
	public function testIfFunctionConditions( string $condition, string $expected ): void {
		$result = $this->assertQuery( "SELECT IF($condition, 'yes', 'no') AS result" );
		$this->assertSame( $expected, $result[0]->result );
	}

	public function ifFunctionConditions(): array {
		return array(
			'null'                    => array( 'NULL', 'no' ),
			'true'                    => array( 'TRUE', 'yes' ),
			'false'                   => array( 'FALSE', 'no' ),
			'true comparison'         => array( '1 = 1', 'yes' ),
			'false comparison'        => array( '1 = 2', 'no' ),
			'string comparison'       => array( "'a' = 'a'", 'yes' ),
			'null comparison'         => array( '1 = NULL', 'no' ),
			'zero'                    => array( '0', 'no' ),
			'one'                     => array( '1', 'yes' ),
			'positive integer'        => array( '2', 'yes' ),
			'negative integer'        => array( '-1', 'yes' ),
			'positive fraction'       => array( '0.5', 'yes' ),
			'negative fraction'       => array( '-0.5', 'yes' ),
			'zero fraction'           => array( '0.0', 'no' ),
			'empty string'            => array( "''", 'no' ),
			'whitespace'              => array( "'  '", 'no' ),
			'nonnumeric string'       => array( "'abc'", 'no' ),
			'zero string'             => array( "'0'", 'no' ),
			'zero fraction string'    => array( "'0.0'", 'no' ),
			'one string'              => array( "'1'", 'yes' ),
			'positive string'         => array( "'2'", 'yes' ),
			'negative string'         => array( "'-2'", 'yes' ),
			'fraction string'         => array( "'0.5'", 'yes' ),
			'numeric prefix'          => array( "'2abc'", 'yes' ),
			'zero prefix'             => array( "'0abc'", 'no' ),
			'nonnumeric prefix'       => array( "'abc2'", 'no' ),
			'fraction prefix'         => array( "'0.5abc'", 'yes' ),
			'leading whitespace'      => array( "'  -2abc'", 'yes' ),
			'scientific notation'     => array( "'1e-10'", 'yes' ),
			'computed condition'      => array( 'ABS(-1)', 'yes' ),
			'parenthesized condition' => array( '(1 + 2) > 2', 'yes' ),
			'subquery condition'      => array( '(SELECT 1)', 'yes' ),
		);
	}

	/**
	 * @dataProvider ifFunctionResults
	 */
	public function testIfFunctionResults( string $expression, ?string $expected ): void {
		$result = $this->assertQuery( "SELECT $expression AS result" );
		$this->assertSame( $expected, $result[0]->result );
	}

	public function ifFunctionResults(): array {
		return array(
			'null true branch'  => array( "IF(1, NULL, 'no')", null ),
			'null false branch' => array( "IF(0, 'yes', NULL)", null ),
			'null branches'     => array( 'IF(1, NULL, NULL)', null ),
			'integer result'    => array( 'IF(1, 2, 3)', '2' ),
			'large integer'     => array( 'IF(1, 9223372036854775807, 0)', '9223372036854775807' ),
			'fraction result'   => array( 'IF(0, 0.5, 1.5)', '1.5' ),
			'nul byte'          => array( "IF(1, 'a\\0b', 'no')", "a\0b" ),
			'nested calls'      => array( "IF(IF(1, 1, 0), IF(0, 'no', 'yes'), 'no')", 'yes' ),
			'arithmetic'        => array( '2 * IF(1, 3 + 4, 5) + 1', '15' ),
		);
	}

	public function testIfFunctionEvaluatesOnlyTheSelectedBranch(): void {
		$calls    = array();
		$callback = static function ( $value ) use ( &$calls ) {
			$calls[] = $value;
			return $value;
		};
		if ( $this->sqlite instanceof Pdo\Sqlite ) {
			$this->sqlite->createFunction( 'if_test_probe', $callback, 1 );
		} else {
			$this->sqlite->sqliteCreateFunction( 'if_test_probe', $callback, 1 );
		}

		$result = $this->assertQuery( 'SELECT IF(if_test_probe(1), if_test_probe(2), if_test_probe(3)) AS result' );
		$this->assertSame( '2', $result[0]->result );
		$this->assertSame( array( 1, 2 ), $calls );

		$calls  = array();
		$result = $this->assertQuery( 'SELECT IF(if_test_probe(0), if_test_probe(2), if_test_probe(3)) AS result' );
		$this->assertSame( '3', $result[0]->result );
		$this->assertSame( array( 0, 3 ), $calls );
	}

	public function testIfFunctionInInsertSelect(): void {
		$this->assertQuery( 'CREATE TABLE source (id INT, post_type VARCHAR(20))' );
		$this->assertQuery( "INSERT INTO source VALUES (0, 'page'), (1, 'product')" );
		$this->assertQuery( 'CREATE TABLE target (id INT, post_type VARCHAR(20))' );
		$this->assertQuery( "INSERT INTO target SELECT id, IF(id > 0, post_type, 'post') FROM source" );

		$result = $this->assertQuery( 'SELECT post_type FROM target ORDER BY id' );
		$this->assertSame( array( 'post', 'product' ), array_column( $result, 'post_type' ) );
	}

	public function testVersionFunction(): void {
		$result = $this->query( 'SELECT VERSION()' );
		$this->assertSame( '8.0.38-mysql-on-sqlite-' . SQLITE_DRIVER_VERSION, $result[0]->{'VERSION()'} );
	}

	public function testFromBase64Function(): void {
		// Basic decoding.
		$result = $this->assertQuery( "SELECT FROM_BASE64('SGVsbG8gV29ybGQ=') AS decoded" );
		$this->assertSame( 'Hello World', $result[0]->decoded );

		// Empty string.
		$result = $this->assertQuery( "SELECT FROM_BASE64('') AS decoded" );
		$this->assertSame( '', $result[0]->decoded );

		// NULL input returns NULL.
		$result = $this->assertQuery( 'SELECT FROM_BASE64(NULL) AS decoded' );
		$this->assertNull( $result[0]->decoded );

		// Binary data round-trip.
		$result = $this->assertQuery( "SELECT FROM_BASE64(TO_BASE64('binary\\0data')) AS decoded" );
		$this->assertSame( "binary\0data", $result[0]->decoded );
	}

	public function testToBase64Function(): void {
		// Basic encoding.
		$result = $this->assertQuery( "SELECT TO_BASE64('Hello World') AS encoded" );
		$this->assertSame( 'SGVsbG8gV29ybGQ=', $result[0]->encoded );

		// Empty string.
		$result = $this->assertQuery( "SELECT TO_BASE64('') AS encoded" );
		$this->assertSame( '', $result[0]->encoded );

		// NULL input returns NULL.
		$result = $this->assertQuery( 'SELECT TO_BASE64(NULL) AS encoded' );
		$this->assertNull( $result[0]->encoded );

		// Round-trip: TO_BASE64(FROM_BASE64(x)) = x.
		$result = $this->assertQuery( "SELECT TO_BASE64(FROM_BASE64('dGVzdA==')) AS encoded" );
		$this->assertSame( 'dGVzdA==', $result[0]->encoded );
	}

	public function testSubstringFunction(): void {
		$result = $this->assertQuery( "SELECT SUBSTRING('abcdef', 1, 3) AS s" );
		$this->assertSame( 'abc', $result[0]->s );

		$result = $this->assertQuery( "SELECT SUBSTRING('abcdef', 4) AS s" );
		$this->assertSame( 'def', $result[0]->s );

		$result = $this->assertQuery( "SELECT SUBSTRING('abcdef' FROM 1 FOR 3) AS s" );
		$this->assertSame( 'abc', $result[0]->s );

		$result = $this->assertQuery( "SELECT SUBSTRING('abcdef' FROM 4) AS s" );
		$this->assertSame( 'def', $result[0]->s );
	}

	/**
	 * Test CREATE TABLE with DEFAULT (now()) - GitHub issue #300
	 * Tests that DEFAULT with function calls in parentheses works correctly in AST driver.
	 *
	 * @see https://github.com/WordPress/sqlite-database-integration/issues/300
	 */
	public function testCreateTableWithDefaultNowFunction(): void {
		// Test the exact SQL from the issue
		$this->assertQuery(
			'CREATE TABLE `test_now_default` (
				`id` int NOT NULL,
				`updated` timestamp NOT NULL DEFAULT (now()) ON UPDATE CURRENT_TIMESTAMP
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;'
		);

		// Insert a row to verify the default value works
		$this->assertQuery( 'INSERT INTO test_now_default (id) VALUES (1)' );
		$result = $this->assertQuery( 'SELECT * FROM test_now_default WHERE id = 1' );
		$this->assertCount( 1, $result );

		// Verify the updated timestamp was set (should match YYYY-MM-DD HH:MM:SS format)
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->updated );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE test_now_default' );
		$results = $this->last_result;
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `test_now_default` (',
					'  `id` int NOT NULL,',
					'  `updated` timestamp NOT NULL DEFAULT (now()) ON UPDATE CURRENT_TIMESTAMP',
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci',
				)
			),
			$results[0]->{'Create Table'}
		);

		// DESCRIBE
		$this->assertQuery( 'DESCRIBE test_now_default' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'updated',
					'Type'    => 'timestamp',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'now()',
					'Extra'   => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP',
				),
			),
			$results
		);

		// Verify the translated SQLite definition.
		$result = $this->sqlite->query( 'PRAGMA table_info(test_now_default)' )->fetchAll();
		$this->assertSame( null, $result[0]['dflt_value'] );
		$this->assertSame( 'CURRENT_TIMESTAMP', $result[1]['dflt_value'] );
	}

	public function testCreateTableWithDefaultExpressions(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id int NOT NULL,
				col1 int NOT NULL DEFAULT (1 + 2),
				col2 datetime NOT NULL DEFAULT (DATE_ADD(NOW(), INTERVAL 1 YEAR)),
				col3 varchar(255) NOT NULL DEFAULT (CONCAT(\'a\', \'b\'))
			)'
		);

		// Insert a row and verify the default values
		$this->assertQuery( 'INSERT INTO t (id) VALUES (1)' );
		$this->assertQuery( 'SELECT * FROM t WHERE id = 1' );
		$results = $this->last_result;
		$this->assertEquals( 3, $results[0]->col1 );
		$this->assertStringStartsWith( ( gmdate( 'Y' ) + 1 ) . '-', $results[0]->col2 );
		$this->assertEquals( 'ab', $results[0]->col3 );

		// SHOW CREATE TABLE
		$this->assertQuery( 'SHOW CREATE TABLE t' );
		$results = $this->last_result;
		$this->assertEquals(
			implode(
				"\n",
				array(
					'CREATE TABLE `t` (',
					'  `id` int NOT NULL,',
					'  `col1` int NOT NULL DEFAULT (1 + 2),',
					'  `col2` datetime NOT NULL DEFAULT (DATE_ADD(NOW(), INTERVAL 1 YEAR)),',
					"  `col3` varchar(255) NOT NULL DEFAULT (CONCAT('a' , 'b'))",
					') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
				)
			),
			$results[0]->{'Create Table'}
		);

		// DESCRIBE
		$this->assertQuery( 'DESCRIBE t' );
		$results = $this->last_result;
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'id',
					'Type'    => 'int',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'col1',
					'Type'    => 'int',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => '1 + 2',
					'Extra'   => 'DEFAULT_GENERATED',
				),
				(object) array(
					'Field'   => 'col2',
					'Type'    => 'datetime',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => 'DATE_ADD(NOW(), INTERVAL 1 YEAR)',
					'Extra'   => 'DEFAULT_GENERATED',
				),
				(object) array(
					'Field'   => 'col3',
					'Type'    => 'varchar(255)',
					'Null'    => 'NO',
					'Key'     => '',
					'Default' => "CONCAT('a' , 'b')",
					'Extra'   => 'DEFAULT_GENERATED',
				),
			),
			$results
		);

		// Verify the translated SQLite definition.
		$result = $this->sqlite->query( 'PRAGMA table_info(t)' )->fetchAll();
		$this->assertSame( null, $result[0]['dflt_value'] );
		$this->assertSame( '1 + 2', $result[1]['dflt_value'] );
		$this->assertSame(
			"CASE WHEN LENGTH(CURRENT_TIMESTAMP) = 10 THEN DATE(CURRENT_TIMESTAMP, (1) || ' YEAR') ELSE DATETIME(CURRENT_TIMESTAMP, (1) || ' YEAR') END",
			$result[2]['dflt_value']
		);
		$this->assertSame( "('a' || 'b')", $result[3]['dflt_value'] );
	}

	public function testReverseFunction(): void {
		// Normal reverse.
		$result = $this->assertQuery( "SELECT REVERSE('aoeuidhtns') AS reversed" );
		$this->assertSame( 'snthdiueoa', $result[0]->reversed );

		// Unicode reverse.
		$result = $this->assertQuery( "SELECT REVERSE('Héllö Wörld!') AS reversed" );
		$this->assertSame( '!dlröW ölléH', $result[0]->reversed );

		// Emoji reverse.
		$result = $this->assertQuery( "SELECT REVERSE('Text with 😁😂🤣 emoji 🚀') AS reversed" );
		$this->assertSame( '🚀 ijome 🤣😂😁 htiw txeT', $result[0]->reversed );

		// Newline reverse.
		$result = $this->assertQuery( "SELECT REVERSE('Héllö\nWörld!') AS reversed" );
		$this->assertSame( "!dlröW\nölléH", $result[0]->reversed );

		// Empty string.
		$result = $this->assertQuery( "SELECT REVERSE('') AS reversed" );
		$this->assertSame( '', $result[0]->reversed );

		// NULL input returns NULL.
		$result = $this->assertQuery( 'SELECT REVERSE(NULL) AS reversed' );
		$this->assertNull( $result[0]->reversed );
	}

	public function testGroupConcatFunction(): void {
		$this->assertQuery( 'CREATE TABLE t (g INT, x VARCHAR(10), y INT, z VARCHAR(10))' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'b', 2, 'p'), (1, 'a', 1, NULL), (2, 'c', 1, 'r'), (2, 'a,b', 2, 's')" );

		$tests = array(
			// The default separator is ",".
			'GROUP_CONCAT(x)'                         => array( 'b,a', 'c,a,b' ),
			"GROUP_CONCAT(x SEPARATOR ',')"           => array( 'b,a', 'c,a,b' ),
			"GROUP_CONCAT(x SEPARATOR '; ')"          => array( 'b; a', 'c; a,b' ),
			"GROUP_CONCAT(x SEPARATOR '')"            => array( 'ba', 'ca,b' ),
			"GROUP_CONCAT(x SEPARATOR 'it''s')"       => array( "bit'sa", "cit'sa,b" ),
			// Several expressions are concatenated per row.
			'GROUP_CONCAT(x, y)'                      => array( 'b2,a1', 'c1,a,b2' ),
			"GROUP_CONCAT(x, '-', y SEPARATOR ' | ')" => array( 'b-2 | a-1', 'c-1 | a,b-2' ),
			// Each expression keeps its own boundaries ("||" binds more tightly than "+").
			'GROUP_CONCAT(y + 1, y * 10)'             => array( '320,210', '210,320' ),
			// Rows with a NULL value are skipped.
			'GROUP_CONCAT(z)'                         => array( 'p', 'r,s' ),
			'GROUP_CONCAT(x, z)'                      => array( 'bp', 'cr,a,bs' ),
			"UPPER(GROUP_CONCAT(x SEPARATOR '/'))"    => array( 'B/A', 'C/A,B' ),
		);
		foreach ( $tests as $expression => $expected ) {
			$result = $this->assertQuery( "SELECT $expression AS result FROM t GROUP BY g ORDER BY g" );
			$this->assertSame( $expected, array_column( $result, 'result' ), $expression );
		}

		// No rows.
		$result = $this->assertQuery( "SELECT GROUP_CONCAT(x SEPARATOR '; ') AS result FROM t WHERE g = 3" );
		$this->assertNull( $result[0]->result );
	}

	public function testRejectsGroupConcatAsWindowFunction(): void {
		$this->assertQuery( 'CREATE TABLE t (x INT, y INT)' );

		$driver_message = "This version of MySQL doesn't yet support 'group_concat as window function'";
		$queries        = array(
			'SELECT GROUP_CONCAT(x) OVER () FROM t',
			'SELECT GROUP_CONCAT(DISTINCT x, y ORDER BY 2) OVER (PARTITION BY y) FROM t',
		);
		foreach ( $queries as $query ) {
			$exception = $this->assertQueryError(
				$query,
				'SQLSTATE[42000]: Syntax error or access violation: 1235 ' . $driver_message
			);
			$this->assertSame( '42000', $exception->getCode() );
			$this->assertSame( array( '42000', 1235, $driver_message ), $exception->errorInfo );
		}
	}

	public function testGroupConcatFunctionWithOrderBy(): void {
		$this->assertQuery( 'CREATE TABLE t (g INT, x VARCHAR(10), y INT)' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'b', 2), (1, 'a', 1), (1, 'b', 3), (2, 'c', 1), (2, 'a,b', 2)" );

		$tests = array(
			'GROUP_CONCAT(x ORDER BY y DESC)'          => array( 'b,b,a', 'a,b,c' ),
			"GROUP_CONCAT(x ORDER BY y DESC SEPARATOR '; ')" => array( 'b; b; a', 'a,b; c' ),
			"GROUP_CONCAT(x ORDER BY x, y DESC SEPARATOR '|')" => array( 'a|b|b', 'a,b|c' ),
			'GROUP_CONCAT(DISTINCT x ORDER BY x DESC)' => array( 'b,a', 'c,a,b' ),
			// Parentheses and unary plus preserve integer positions.
			'GROUP_CONCAT(x ORDER BY 1)'               => array( 'a,b,b', 'a,b,c' ),
			'GROUP_CONCAT(x ORDER BY +1)'              => array( 'a,b,b', 'a,b,c' ),
			'GROUP_CONCAT(x ORDER BY +(+01))'          => array( 'a,b,b', 'a,b,c' ),
			'GROUP_CONCAT(x, y ORDER BY 2 DESC)'       => array( 'b3,b2,a1', 'a,b2,c1' ),
			"GROUP_CONCAT(x ORDER BY (1) DESC SEPARATOR '|')" => array( 'b|b|a', 'c|a,b' ),
			// MySQL uses the low 32 bits of integer positions.
			'GROUP_CONCAT(x ORDER BY 4294967297)'      => array( 'a,b,b', 'a,b,c' ),
			'GROUP_CONCAT(x, y ORDER BY 9223372036854775810 DESC)' => array( 'b3,b2,a1', 'a,b2,c1' ),
			// These constants leave the ordering to the second term, position 1.
			'GROUP_CONCAT(x ORDER BY +1 + 1, 1 DESC)'  => array( 'b,b,a', 'c,a,b' ),
			'GROUP_CONCAT(x ORDER BY -1, 1 DESC)'      => array( 'b,b,a', 'c,a,b' ),
			'GROUP_CONCAT(x ORDER BY 2.0, 1 DESC)'     => array( 'b,b,a', 'c,a,b' ),
			'GROUP_CONCAT(x ORDER BY 18446744073709551616, 1 DESC)' => array( 'b,b,a', 'c,a,b' ),
		);
		foreach ( $tests as $expression => $expected ) {
			$query = "SELECT $expression AS result FROM t GROUP BY g ORDER BY g";

			// ORDER BY in an aggregate function requires SQLite 3.44.0.
			if ( version_compare( $this->engine->get_sqlite_version(), '3.44.0', '<' ) ) {
				$this->assertQueryError(
					$query,
					'MySQL query not supported. Cause: GROUP_CONCAT() with ORDER BY requires SQLite 3.44.0 or newer'
				);
				continue;
			}

			$result = $this->assertQuery( $query );
			$this->assertSame( $expected, array_column( $result, 'result' ), $expression );
		}
	}

	/**
	 * @dataProvider invalidGroupConcatOrderPositions
	 */
	public function testRejectsInvalidGroupConcatOrderPosition( string $expression, string $position ): void {
		$this->assertQuery( 'CREATE TABLE t (x INT, y INT)' );

		$driver_message = "Unknown column '$position' in 'order clause'";
		$exception      = $this->assertQueryError(
			"SELECT $expression FROM t",
			'SQLSTATE[42S22]: Column not found: 1054 ' . $driver_message
		);
		$this->assertSame( '42S22', $exception->getCode() );
		$this->assertSame( array( '42S22', 1054, $driver_message ), $exception->errorInfo );
	}

	public static function invalidGroupConcatOrderPositions(): array {
		return array(
			array( 'GROUP_CONCAT(x ORDER BY 2)', '2' ),
			array( 'GROUP_CONCAT(x ORDER BY 02)', '02' ),
			array( 'GROUP_CONCAT(x ORDER BY (000))', '000' ),
			array( 'GROUP_CONCAT(x ORDER BY +2)', '2' ),
			array( 'GROUP_CONCAT(x ORDER BY (+002))', '002' ),
			array( 'GROUP_CONCAT(x ORDER BY 2147483648)', '2147483648' ),
			array( 'GROUP_CONCAT(x ORDER BY 4294967296)', '4294967296' ),
			array( 'GROUP_CONCAT(x ORDER BY 18446744073709551615)', '18446744073709551615' ),
			array( 'GROUP_CONCAT(x ORDER BY y, 0)', '0' ),
			array( 'GROUP_CONCAT(x ORDER BY 2) OVER ()', '2' ),
			array( 'GROUP_CONCAT(DISTINCT x, y ORDER BY 3) OVER (PARTITION BY y)', '3' ),
			array( 'GROUP_CONCAT(DISTINCT x, y ORDER BY 3)', '3' ),
			array( "GROUP_CONCAT(DISTINCT x ORDER BY 2 SEPARATOR ';')", '2' ),
		);
	}

	public function testGroupConcatFunctionWithDistinctAndSeparator(): void {
		$this->assertQuery( 'CREATE TABLE t (g INT, x VARCHAR(10))' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'b'), (1, 'a'), (1, 'b')" );

		// The default separator works with DISTINCT.
		$result = $this->assertQuery( "SELECT GROUP_CONCAT(DISTINCT x SEPARATOR ',') AS result FROM t" );
		$this->assertSame( 'b,a', $result[0]->result );

		// SQLite allows DISTINCT only with a single argument.
		$this->assertQueryError(
			"SELECT GROUP_CONCAT(DISTINCT x SEPARATOR '; ') AS result FROM t",
			'MySQL query not supported. Cause: GROUP_CONCAT() with DISTINCT and a SEPARATOR other than ","'
		);

		// MySQL compares the values of several expressions separately, not their
		// concatenation: ('a', 'bc') and ('ab', 'c') are two different values.
		$this->assertQueryError(
			'SELECT GROUP_CONCAT(DISTINCT x, x) AS result FROM t',
			'MySQL query not supported. Cause: GROUP_CONCAT() with DISTINCT and several expressions'
		);
	}

	public function testCreateTableLike(): void {
		$this->assertQuery(
			'CREATE TABLE parent_tbl (
				id INT PRIMARY KEY
			) ENGINE=InnoDB'
		);
		$this->assertQuery( 'INSERT INTO parent_tbl (id) VALUES (1)' );

		$this->assertQuery(
			"CREATE TABLE orig_tbl (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				parent_id INT NOT NULL,
				slug VARCHAR(60) NOT NULL DEFAULT '',
				age INT NOT NULL,
				note VARCHAR(100) NULL DEFAULT 'hi' COMMENT 'note col',
				PRIMARY KEY (id),
				UNIQUE KEY uniq_slug (slug),
				KEY idx_note (note(10) DESC),
				CONSTRAINT fk_orig_parent FOREIGN KEY (parent_id) REFERENCES parent_tbl (id) ON DELETE CASCADE,
				CONSTRAINT chk_orig_age CHECK (age >= 0)
			) ENGINE=InnoDB AUTO_INCREMENT=100 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci COMMENT='orig comment'"
		);
		$this->assertQuery( "INSERT INTO orig_tbl (id, parent_id, slug, age) VALUES (100, 1, 'a', 10)" );

		// Basic CREATE TABLE ... LIKE copies structure, indexes, CHECK constraints, and table options,
		// omits data and foreign keys, and resets AUTO_INCREMENT.
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE copy_tbl LIKE orig_tbl' ) );
		$rows = $this->assertQuery( 'SELECT * FROM copy_tbl' );
		$this->assertSame( array(), $rows );

		// Verify AUTO_INCREMENT resets to 1 and FOREIGN KEY is not copied (parent_id 999 succeeds).
		$this->assertQuery( "INSERT INTO copy_tbl (parent_id, slug, age) VALUES (999, 'first', 5)" );
		$inserted = $this->assertQuery( 'SELECT id, parent_id, slug, age, note FROM copy_tbl' );
		$this->assertEquals(
			array(
				(object) array(
					'id'        => '1',
					'parent_id' => '999',
					'slug'      => 'first',
					'age'       => '5',
					'note'      => 'hi',
				),
			),
			$inserted
		);

		// Verify UNIQUE index is preserved.
		$this->assertQueryError(
			"INSERT INTO copy_tbl (parent_id, slug, age) VALUES (999, 'first', 6)",
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: copy_tbl.slug'
		);

		// Verify CHECK constraint is copied and enforced with a newly generated name.
		$this->assertQueryError(
			"INSERT INTO copy_tbl (parent_id, slug, age) VALUES (999, 'neg', -1)",
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: copy_tbl_chk_1'
		);

		$check_rows = $this->assertQuery(
			"SELECT tc.CONSTRAINT_NAME, tc.ENFORCED, cc.CHECK_CLAUSE
			FROM information_schema.table_constraints tc
			JOIN information_schema.check_constraints cc
				ON cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
			WHERE tc.TABLE_NAME = 'copy_tbl' AND tc.CONSTRAINT_TYPE = 'CHECK'"
		);
		$this->assertCount( 1, $check_rows );
		$this->assertSame( 'copy_tbl_chk_1', $check_rows[0]->CONSTRAINT_NAME );
		$this->assertSame( 'YES', $check_rows[0]->ENFORCED );
		$this->assertSame( 'age >= 0', $check_rows[0]->CHECK_CLAUSE );

		// Verify no FOREIGN KEY metadata was copied.
		$fk_rows = $this->assertQuery(
			"SELECT CONSTRAINT_NAME FROM information_schema.referential_constraints WHERE TABLE_NAME = 'copy_tbl'"
		);
		$this->assertSame( array(), $fk_rows );
		$kcu_fk_rows = $this->assertQuery(
			"SELECT CONSTRAINT_NAME FROM information_schema.key_column_usage
			WHERE TABLE_NAME = 'copy_tbl' AND REFERENCED_COLUMN_NAME IS NOT NULL"
		);
		$this->assertSame( array(), $kcu_fk_rows );

		// Verify PRIMARY KEY and UNIQUE rows were copied in key_column_usage.
		$kcu_rows = $this->assertQuery(
			"SELECT CONSTRAINT_NAME, COLUMN_NAME FROM information_schema.key_column_usage
			WHERE TABLE_NAME = 'copy_tbl' ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION"
		);
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_NAME' => 'PRIMARY',
					'COLUMN_NAME'     => 'id',
				),
				(object) array(
					'CONSTRAINT_NAME' => 'uniq_slug',
					'COLUMN_NAME'     => 'slug',
				),
			),
			$kcu_rows
		);

		// Verify SHOW CREATE TABLE preserves columns, indexes, prefix/DESC, comments, charset/collation, and resets AUTO_INCREMENT.
		$show = $this->assertQuery( 'SHOW CREATE TABLE copy_tbl' );
		$this->assertSame( 'copy_tbl', $show[0]->Table );
		$ddl = $show[0]->{'Create Table'};
		$this->assertStringContainsString( 'CREATE TABLE `copy_tbl`', $ddl );
		$this->assertStringContainsString( "COMMENT 'note col'", $ddl );
		$this->assertStringContainsString( 'UNIQUE KEY `uniq_slug` (`slug`)', $ddl );
		$this->assertStringContainsString( 'KEY `idx_note` (`note`(10) DESC)', $ddl );
		$this->assertStringContainsString( 'CONSTRAINT `copy_tbl_chk_1` CHECK (age >= 0)', $ddl );
		$this->assertStringNotContainsString( 'FOREIGN KEY', $ddl );
		$this->assertStringContainsString( 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci', $ddl );
		$this->assertStringContainsString( "COMMENT='orig comment'", $ddl );

		// Parenthesized syntax: CREATE TABLE copy_paren (LIKE orig_tbl).
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE copy_paren (LIKE orig_tbl)' ) );
		$this->assertSame( array(), $this->assertQuery( 'SELECT * FROM copy_paren' ) );

		// Check constraint name collision avoidance: pre-occupy colliding_tbl_chk_1 on another table.
		$this->assertQuery( 'CREATE TABLE other_chk (x INT, CONSTRAINT colliding_tbl_chk_1 CHECK (x > 0))' );
		$this->assertQuery( 'CREATE TABLE colliding_tbl LIKE orig_tbl' );
		$colliding_checks = $this->assertQuery(
			"SELECT CONSTRAINT_NAME FROM information_schema.table_constraints
			WHERE TABLE_NAME = 'colliding_tbl' AND CONSTRAINT_TYPE = 'CHECK'"
		);
		$this->assertSame( 'colliding_tbl_chk_2', $colliding_checks[0]->CONSTRAINT_NAME );

		// IF NOT EXISTS is a no-op when target exists.
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE IF NOT EXISTS copy_tbl LIKE orig_tbl' ) );
		$this->assertCount( 1, $this->assertQuery( 'SELECT * FROM copy_tbl' ) );

		// Target already exists without IF NOT EXISTS throws 1050.
		$duplicate_error = $this->assertQueryError(
			'CREATE TABLE copy_tbl LIKE orig_tbl',
			"SQLSTATE[42S01]: Base table or view already exists: 1050 Table 'copy_tbl' already exists"
		);
		$this->assertSame( array( '42S01', 1050, "Table 'copy_tbl' already exists" ), $duplicate_error->errorInfo );

		// Self-clone without IF NOT EXISTS throws 1050.
		$this->assertQueryError(
			'CREATE TABLE orig_tbl LIKE orig_tbl',
			"SQLSTATE[42S01]: Base table or view already exists: 1050 Table 'orig_tbl' already exists"
		);

		// Missing source table throws 1146.
		$missing_error = $this->assertQueryError(
			'CREATE TABLE from_missing LIKE does_not_exist',
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'does_not_exist' doesn't exist"
		);
		$this->assertSame( array( '42S02', 1146, "Table 'does_not_exist' doesn't exist" ), $missing_error->errorInfo );

		// Verify missing source table did not leave metadata behind.
		$this->assertSame(
			array(),
			$this->assertQuery( "SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_NAME = 'from_missing'" )
		);

		// Temporary table shadowing persistent table via CREATE TEMPORARY TABLE orig_tbl LIKE orig_tbl.
		$this->assertSame( 0, $this->assertQuery( 'CREATE TEMPORARY TABLE orig_tbl LIKE orig_tbl' ) );
		$this->assertSame( array(), $this->assertQuery( 'SELECT * FROM orig_tbl' ) );
		$this->assertQuery( "INSERT INTO orig_tbl (parent_id, slug, age) VALUES (999, 'tmp-row', 20)" );
		$this->assertSame( '1', $this->assertQuery( 'SELECT id FROM orig_tbl' )[0]->id );

		// Creating a persistent table from a temporary source creates a persistent table.
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE perm_from_tmp LIKE orig_tbl' ) );
		$this->assertQuery( 'DROP TEMPORARY TABLE orig_tbl' );
		$this->assertSame( '100', $this->assertQuery( 'SELECT id FROM orig_tbl' )[0]->id );
		$this->assertSame( array(), $this->assertQuery( 'SELECT * FROM perm_from_tmp' ) );

		// Creating a table LIKE an information_schema table is rejected cleanly.
		$this->assertQueryError(
			'CREATE TABLE is_copy LIKE information_schema.tables',
			'MySQL query not supported. Cause: CREATE TABLE ... LIKE on information_schema tables is currently not supported'
		);
		$this->assertQueryError(
			'CREATE TABLE information_schema.bad_copy LIKE orig_tbl',
			"Access denied for user 'root'@'%' to database 'information_schema'"
		);
	}

	public function testCreateTableLikeWithShadowedTargetQualifiesIndexes(): void {
		$this->assertQuery(
			'CREATE TABLE src_shadow (
				id INT AUTO_INCREMENT,
				x INT,
				y INT,
				PRIMARY KEY (id, y),
				UNIQUE KEY ux (x),
				KEY idx_y (y)
			)'
		);

		// Shadow persistent target name with a temporary table.
		$this->assertQuery( 'CREATE TEMPORARY TABLE dst_shadow (x INT)' );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_shadow LIKE src_shadow' ) );
		$this->assertQuery( 'DROP TEMPORARY TABLE dst_shadow' );

		// Verify persistent clone has the compound PRIMARY KEY unique index on (id, y).
		$main_indexes = $this->sqlite->query( "PRAGMA main.index_list('dst_shadow')" )->fetchAll( PDO::FETCH_ASSOC );
		$main_primary = null;
		foreach ( $main_indexes as $index ) {
			if ( '_wp_sqlite_dst_shadow__primary' === $index['name'] ) {
				$main_primary = $index;
				break;
			}
		}
		$this->assertNotNull( $main_primary );
		$this->assertSame( 1, (int) $main_primary['unique'] );
		$main_primary_cols = array_column(
			$this->sqlite->query( "PRAGMA main.index_info('_wp_sqlite_dst_shadow__primary')" )->fetchAll( PDO::FETCH_ASSOC ),
			'name'
		);
		$this->assertSame( array( 'id', 'y' ), $main_primary_cols );

		// Persistent clone must still enforce UNIQUE(x) and compound PK UNIQUE(id, y).
		$this->assertQuery( 'INSERT INTO dst_shadow (id, x, y) VALUES (1, 10, 100)' );
		$this->assertQueryError(
			'INSERT INTO dst_shadow (id, x, y) VALUES (2, 10, 200)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: dst_shadow.x'
		);
		$this->assertQueryError(
			'INSERT INTO dst_shadow (id, x, y) VALUES (1, 20, 100)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: dst_shadow.id'
		);

		// Shadowing in the opposite direction: temporary clone alongside persistent table.
		$this->assertSame( 0, $this->assertQuery( 'CREATE TEMPORARY TABLE dst_shadow LIKE src_shadow' ) );
		$temp_indexes = $this->sqlite->query( "PRAGMA temp.index_list('dst_shadow')" )->fetchAll( PDO::FETCH_ASSOC );
		$temp_primary = null;
		foreach ( $temp_indexes as $index ) {
			if ( '_wp_sqlite_dst_shadow__primary' === $index['name'] ) {
				$temp_primary = $index;
				break;
			}
		}
		$this->assertNotNull( $temp_primary );
		$this->assertSame( 1, (int) $temp_primary['unique'] );
		$temp_primary_cols = array_column(
			$this->sqlite->query( "PRAGMA temp.index_info('_wp_sqlite_dst_shadow__primary')" )->fetchAll( PDO::FETCH_ASSOC ),
			'name'
		);
		$this->assertSame( array( 'id', 'y' ), $temp_primary_cols );

		$this->assertQuery( 'INSERT INTO dst_shadow (id, x, y) VALUES (1, 50, 500)' );
		$this->assertQueryError(
			'INSERT INTO dst_shadow (id, x, y) VALUES (2, 50, 600)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: dst_shadow.x'
		);
		$this->assertQuery( 'DROP TEMPORARY TABLE dst_shadow' );
		$this->assertSame( '10', $this->assertQuery( 'SELECT x FROM dst_shadow' )[0]->x );
	}

	public function testCreateTableLikePreservesCheckClauseAcrossSqlModes(): void {
		// Create source with ANSI_QUOTES disabled so "b" is a string literal.
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery(
			'CREATE TABLE src_chk_mode (
				a VARCHAR(10),
				b VARCHAR(10),
				CONSTRAINT chk_dq CHECK (a <> "b"),
				CONSTRAINT `chk``paren` CHECK (a <> \'c)d\')
			)'
		);

		// Switch to ANSI_QUOTES and clone via both LIKE forms plus a chained clone.
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_chk_mode LIKE src_chk_mode' ) );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_chk_paren (LIKE src_chk_mode)' ) );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_chk_chain LIKE dst_chk_mode' ) );

		foreach ( array( 'dst_chk_mode', 'dst_chk_paren', 'dst_chk_chain' ) as $target ) {
			$this->assertQueryError(
				"INSERT INTO $target (a, b) VALUES ('b', 'c')",
				"SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: {$target}_chk_1"
			);
			$this->assertQueryError(
				"INSERT INTO $target (a, b) VALUES ('c)d', 'x')",
				"SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: {$target}_chk_2"
			);
			$this->assertQuery( "INSERT INTO $target (a, b) VALUES ('x', 'b')" );
		}

		// Reverse direction: ANSI_QUOTES active on create ("b" is column b), disabled on LIKE.
		$this->assertQuery( 'CREATE TABLE src_chk_ansi (a VARCHAR(10), b VARCHAR(10), CHECK (a <> "b"))' );
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_chk_ansi LIKE src_chk_ansi' ) );
		$this->assertQueryError(
			"INSERT INTO dst_chk_ansi (a, b) VALUES ('b', 'b')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: dst_chk_ansi_chk_1'
		);
		$this->assertQuery( "INSERT INTO dst_chk_ansi (a, b) VALUES ('b', 'c')" );

		// PIPES_AS_CONCAT active on create (|| is concatenation), disabled on LIKE.
		$this->assertQuery( "SET sql_mode = 'PIPES_AS_CONCAT'" );
		$this->assertQuery( "CREATE TABLE src_chk_pipes (a VARCHAR(10), b VARCHAR(10), CHECK ((a || b) <> 'xy'))" );
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_chk_pipes LIKE src_chk_pipes' ) );
		$this->assertQueryError(
			"INSERT INTO dst_chk_pipes (a, b) VALUES ('x', 'y')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: dst_chk_pipes_chk_1'
		);
		$this->assertQuery( "INSERT INTO dst_chk_pipes (a, b) VALUES ('x', 'z')" );

		// Temporary source table across ANSI_QUOTES mode change.
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery( 'CREATE TEMPORARY TABLE tmp_chk_src (a VARCHAR(10), b VARCHAR(10), CHECK (a <> "b"))' );
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE perm_from_tmp_chk LIKE tmp_chk_src' ) );
		$this->assertQueryError(
			"INSERT INTO perm_from_tmp_chk (a, b) VALUES ('b', 'c')",
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: perm_from_tmp_chk_chk_1'
		);
		$this->assertQuery( "INSERT INTO perm_from_tmp_chk (a, b) VALUES ('x', 'b')" );
	}

	public function testCreateTableLikeIfNotExistsUsesTargetDatabase(): void {
		$this->assertQuery( 'CREATE TABLE ifne_src (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE ifne_dst (id INT PRIMARY KEY, label VARCHAR(20))' );
		$this->assertQuery( "INSERT INTO ifne_dst VALUES (1, 'keep')" );

		$this->assertQuery( 'USE information_schema' );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE IF NOT EXISTS wp.ifne_dst LIKE wp.ifne_src' ) );
		$this->assertQuery( 'USE wp' );

		$rows = $this->assertQuery( 'SELECT * FROM ifne_dst' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'keep', $rows[0]->label );
	}

	public function testCreateTableLikeDoesNotInheritStaleForeignKeysAfterDrop(): void {
		$this->assertQuery( 'CREATE TABLE fk_parent (id INT PRIMARY KEY)' );
		$this->assertQuery( 'CREATE TABLE fk_reused_dst (a INT, FOREIGN KEY (a) REFERENCES fk_parent (id) ON DELETE CASCADE)' );
		$this->assertQuery( 'DROP TABLE fk_reused_dst' );

		// DROP TABLE must clean up referential_constraints and key_column_usage rows.
		$this->assertSame(
			array(),
			$this->assertQuery( "SELECT CONSTRAINT_NAME FROM information_schema.referential_constraints WHERE TABLE_NAME = 'fk_reused_dst'" )
		);
		$this->assertSame(
			array(),
			$this->assertQuery( "SELECT CONSTRAINT_NAME FROM information_schema.key_column_usage WHERE TABLE_NAME = 'fk_reused_dst'" )
		);

		$this->assertQuery( 'CREATE TABLE fk_plain_src (a INT)' );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE fk_reused_dst LIKE fk_plain_src' ) );

		$this->assertQuery( 'INSERT INTO fk_parent (id) VALUES (1)' );
		$this->assertQuery( 'INSERT INTO fk_reused_dst (a) VALUES (1)' );
		$this->assertQuery( 'DELETE FROM fk_parent WHERE id = 1' );

		// Clone has no foreign key, so its row must remain.
		$rows = $this->assertQuery( 'SELECT a FROM fk_reused_dst' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1', $rows[0]->a );
	}

	public function testCreateTableLikeStripsQualifiedCheckClauses(): void {
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery(
			"CREATE TABLE qchk_src (
				qchk_src INT,
				msg VARCHAR(20),
				CHECK (qchk_src.qchk_src > 0),
				CHECK (wp.qchk_src.qchk_src < 10),
				CHECK (qchk_src.msg <> 'qchk_src.qchk_src')
			)"
		);

		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE qchk_dst LIKE qchk_src' ) );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE qchk_paren (LIKE qchk_src)' ) );

		foreach ( array( 'qchk_dst', 'qchk_paren' ) as $target ) {
			$this->assertQueryError(
				"INSERT INTO $target VALUES (0, 'ok')",
				"SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: {$target}_chk_1"
			);
			$this->assertQueryError(
				"INSERT INTO $target VALUES (10, 'ok')",
				"SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: {$target}_chk_2"
			);
			$this->assertQueryError(
				"INSERT INTO $target VALUES (5, 'qchk_src.qchk_src')",
				"SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: {$target}_chk_3"
			);
			$this->assertQuery( "INSERT INTO $target VALUES (5, 'ok')" );
		}

		// Metadata must also be stripped so later ALTER TABLE rebuilds using temporary table names succeed.
		$this->assertQuery( 'ALTER TABLE qchk_dst ADD COLUMN extra INT' );
		$this->assertQueryError(
			'INSERT INTO qchk_dst VALUES (0, \'ok\', 1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: qchk_dst_chk_1'
		);

		// Numeric column name and keyword source table (wp.order.1).
		$this->assertQuery( 'CREATE TABLE `order` (id INT, `1` INT, CHECK (order.id > 0), CHECK (wp.order.1 < 10))' );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE order_copy LIKE `order`' ) );
		$this->assertQueryError(
			'INSERT INTO order_copy VALUES (1, 10)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: order_copy_chk_2'
		);
		$this->assertQuery( 'INSERT INTO order_copy VALUES (1, 9)' );
		$this->assertQuery( 'ALTER TABLE order_copy ADD COLUMN extra INT' );
		$this->assertQueryError(
			'INSERT INTO order_copy VALUES (1, 10, 1)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: order_copy_chk_2'
		);

		// Qualified CHECK created under ANSI_QUOTES and cloned with ANSI_QUOTES disabled.
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		$this->assertQuery( 'CREATE TABLE qchk_ansi_src (a INT, CHECK ("qchk_ansi_src"."a" > 0))' );
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE qchk_ansi_dst LIKE qchk_ansi_src' ) );
		$this->assertQueryError(
			'INSERT INTO qchk_ansi_dst VALUES (0)',
			'SQLSTATE[23000]: Integrity constraint violation: 19 CHECK constraint failed: qchk_ansi_dst_chk_1'
		);
		$this->assertQuery( 'INSERT INTO qchk_ansi_dst VALUES (1)' );
	}

	public function testCreateTableLikePreservesExpressionDefaultsAcrossSqlModes(): void {
		// Create source with ANSI_QUOTES disabled so "b" is a string literal.
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertQuery(
			'CREATE TABLE src_def_mode (
				id INT PRIMARY KEY,
				a VARCHAR(10) DEFAULT ("b"),
				c BLOB DEFAULT ("d"),
				lit VARCHAR(20) DEFAULT \'DEFAULT ("z")\'
			)'
		);

		// Switch to ANSI_QUOTES and clone via both LIKE forms plus a chained clone.
		$this->assertQuery( "SET sql_mode = 'ANSI_QUOTES'" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_def_mode LIKE src_def_mode' ) );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_def_paren (LIKE src_def_mode)' ) );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_def_chain LIKE dst_def_mode' ) );

		foreach ( array( 'dst_def_mode', 'dst_def_paren', 'dst_def_chain' ) as $target ) {
			$this->assertQuery( "INSERT INTO $target (id) VALUES (1)" );
			$row = $this->assertQuery( "SELECT a, c, lit FROM $target WHERE id = 1" )[0];
			$this->assertSame( 'b', $row->a );
			$this->assertSame( 'd', $row->c );
			$this->assertSame( 'DEFAULT ("z")', $row->lit );
		}

		// PIPES_AS_CONCAT active on create (|| is concatenation), disabled on LIKE.
		$this->assertQuery( "SET sql_mode = 'PIPES_AS_CONCAT'" );
		$this->assertQuery( "CREATE TABLE src_def_pipes (id INT PRIMARY KEY, a VARCHAR(10) DEFAULT ('x' || 'y'))" );
		$this->assertQuery( "SET sql_mode = ''" );
		$this->assertSame( 0, $this->assertQuery( 'CREATE TABLE dst_def_pipes LIKE src_def_pipes' ) );
		$this->assertQuery( 'INSERT INTO dst_def_pipes (id) VALUES (1)' );
		$this->assertSame( 'xy', $this->assertQuery( 'SELECT a FROM dst_def_pipes WHERE id = 1' )[0]->a );
	}
}
