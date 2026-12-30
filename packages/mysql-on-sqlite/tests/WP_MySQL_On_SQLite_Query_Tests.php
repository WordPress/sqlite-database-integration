<?php

use PHPUnit\Framework\TestCase;

$tables = <<<'SQL'
CREATE TABLE wp_users (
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
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE wp_usermeta (
	umeta_id bigint(20) unsigned NOT NULL auto_increment,
	user_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (umeta_id),
	KEY user_id (user_id),
	KEY meta_key (meta_key(191))
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE wp_posts (
	ID bigint(20) unsigned NOT NULL auto_increment,
	post_author bigint(20) unsigned NOT NULL default '0',
	post_date datetime NOT NULL default '0000-00-00 00:00:00',
	post_date_gmt datetime NOT NULL default '0000-00-00 00:00:00',
	post_content longtext NOT NULL,
	post_title text NOT NULL,
	post_excerpt text NOT NULL,
	post_status varchar(20) NOT NULL default 'publish',
	comment_status varchar(20) NOT NULL default 'open',
	ping_status varchar(20) NOT NULL default 'open',
	post_password varchar(255) NOT NULL default '',
	post_name varchar(200) NOT NULL default '',
	to_ping text NOT NULL,
	pinged text NOT NULL,
	post_modified datetime NOT NULL default '0000-00-00 00:00:00',
	post_modified_gmt datetime NOT NULL default '0000-00-00 00:00:00',
	post_content_filtered longtext NOT NULL,
	post_parent bigint(20) unsigned NOT NULL default '0',
	guid varchar(255) NOT NULL default '',
	menu_order int(11) NOT NULL default '0',
	post_type varchar(20) NOT NULL default 'post',
	post_mime_type varchar(100) NOT NULL default '',
	comment_count bigint(20) NOT NULL default '0',
	PRIMARY KEY  (ID),
	KEY post_name (post_name(191)),
	KEY type_status_date (post_type,post_status,post_date,ID),
	KEY post_parent (post_parent),
	KEY post_author (post_author),
	KEY type_status_author (post_type,post_status,post_author)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE wp_postmeta (
	meta_id bigint(20) unsigned NOT NULL auto_increment,
	post_id bigint(20) unsigned NOT NULL default '0',
	meta_key varchar(255) default NULL,
	meta_value longtext,
	PRIMARY KEY  (meta_id),
	KEY post_id (post_id),
	KEY meta_key (meta_key(191))
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE wp_options (
	option_id bigint(20) unsigned NOT NULL auto_increment,
	option_name varchar(191) NOT NULL default '',
	option_value longtext NOT NULL,
	autoload varchar(20) NOT NULL default 'yes',
	PRIMARY KEY  (option_id),
	UNIQUE KEY option_name (option_name),
	KEY autoload (autoload)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL;

/**
 * Unit tests using the WordPress table definitions.
 */
class WP_MySQL_On_SQLite_Query_Tests extends TestCase {
	/** @var WP_MySQL_On_SQLite */
	private $engine;

	/** @var PDO */
	private $sqlite;

	/** @var mixed */
	private $last_result;

	/**
	 *  Before each test, we create a new volatile database and WordPress tables.
	 *
	 * @return void
	 * @throws Exception
	 */
	public function setUp(): void {
		/* This is the DDL for WordPress tables in SQLite syntax. */
		global $tables;
		$queries = explode( ';', $tables );

		$pdo_class    = PHP_VERSION_ID >= 80400 ? Pdo\Sqlite::class : PDO::class;
		$this->sqlite = new $pdo_class( 'sqlite::memory:' );
		$this->engine = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:dbname=wp',
			null,
			null,
			array( 'sqlite_pdo' => $this->sqlite )
		);
		$this->engine->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );

		try {
			$this->engine->beginTransaction();
			foreach ( $queries as $query ) {
				$query = trim( $query );
				if ( empty( $query ) ) {
					continue;
				}
				$this->engine->query( $query );
			}
			$this->engine->commit();
		} catch ( Throwable $e ) {
			$message  = sprintf(
				'Error occurred while creating tables or indexes...<br />Query was: %s<br />',
				var_export( $query, true )
			);
			$message .= sprintf( 'Error message is: %s', $e->getMessage() );
			wp_die( $message, 'Database Error!' );
		}

		/* Mock up some metadata rows. When meta_key starts with _, the custom field isn't visible to the editor.  */
		for ( $i = 1; $i <= 40; $i++ ) {
			$k1 = 'visible_meta_key_' . str_pad( $i, 2, '0', STR_PAD_LEFT );
			$k2 = '_invisible_meta_key_%_percent' . str_pad( $i, 2, '0', STR_PAD_LEFT );
			$this->assertQuery(
				"INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, '$k1', '$k1-value');"
			);
			$this->assertQuery(
				"INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, '$k2', '$k2-value');"
			);
		}

		/* Mock up some transients for testing. Site transients. Two expired, one in the future. */
		$time = - 90;
		foreach ( array( 'tag1', 'tag2', 'tag3' ) as $tag ) {
			$tv = '_site_transient_' . $tag;
			$tt = '_site_transient_timeout_' . $tag;
			$this->assertQuery(
				"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('$tv', '$tag', 'no');"
			);
			$this->assertQuery(
				"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('$tt', UNIX_TIMESTAMP() + $time, 'no');"
			);
			$time += 60;
		}
		/* Ordinary transients. */
		$time = - 90;
		foreach ( array( 'tag4', 'tag5', 'tag6' ) as $tag ) {
			$tv = '_transient_' . $tag;
			$tt = '_transient_timeout_' . $tag;
			$this->assertQuery(
				"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('$tv', '$tag', 'no');"
			);
			$this->assertQuery(
				"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('$tt', UNIX_TIMESTAMP() + $time, 'no');"
			);
			$time += 60;
		}
	}

	public function testGreatestLeast() {
		$q = <<<'QUERY'
SELECT GREATEST('a', 'b') letter;
QUERY;

		$result = $this->assertQuery( $q );
		$actual = $this->last_result;
		$this->assertEquals( 1, count( $actual ) );
		$this->assertEquals( 'b', $actual[0]->letter );

		$q = <<<'QUERY'
SELECT LEAST('a', 'b') letter;
QUERY;

		$result = $this->assertQuery( $q );
		$actual = $this->last_result;
		$this->assertEquals( 1, count( $actual ) );
		$this->assertEquals( 'a', $actual[0]->letter );

		$q = <<<'QUERY'
SELECT GREATEST(2, 1.5) num;
QUERY;

		$result = $this->assertQuery( $q );
		$actual = $this->last_result;
		$this->assertEquals( 1, count( $actual ) );
		$this->assertEquals( 2, $actual[0]->num );

		$q = <<<'QUERY'
SELECT LEAST(2, 1.5, 1.0) num;
QUERY;

		$result = $this->assertQuery( $q );
		$actual = $this->last_result;
		$this->assertEquals( 1, count( $actual ) );
		$this->assertEquals( 1, $actual[0]->num );
	}

	public function testLikeEscapingSimpleNoSemicolon() {
		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key LIKE '\_%'
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 40, count( $actual ) );
	}

	public function testLikeEscapingPercent() {
		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key LIKE '%\_\%\_percent%'
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 40, count( $actual ) );
	}

	public function testLikeEscapingSimpleSemicolon() {
		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key LIKE '\_%';
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 40, count( $actual ) );
	}

	public function testLikeEscapingBasic() {
		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key NOT BETWEEN '_' AND '_z' AND meta_key NOT LIKE '\_%' ORDER BY meta_key LIMIT 30
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 30, count( $actual ) );
		$last = $actual[ count( $actual ) - 1 ]->meta_key;
		$this->assertEquals( 'visible_meta_key_30', $last );
	}

	public function testLikeEscapingParenAfterLike() {
		$q = <<<'QUERY'
	SELECT DISTINCT meta_key
      FROM wp_postmeta
	 WHERE (meta_key != 'hello' AND meta_key NOT LIKE '\_%') AND meta_id > 0
QUERY;

		$this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 40, count( $actual ) );
		$last = $actual[ count( $actual ) - 1 ]->meta_key;
		$this->assertEquals( 'visible_meta_key_40', $last );
	}

	public function testLikeEscapingWithConcatFunction() {
		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key NOT BETWEEN '_' AND '_z' AND meta_key NOT LIKE CONCAT('\_', '%') ORDER BY meta_key LIMIT 30
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 30, count( $actual ) );
		$last = $actual[ count( $actual ) - 1 ]->meta_key;
		$this->assertEquals( 'visible_meta_key_30', $last );
	}

	// https://github.com/WordPress/sqlite-database-integration/issues/19

	public function testHavingWithoutGroupBy() {

		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key NOT BETWEEN '_' AND '_z' HAVING meta_key NOT LIKE '\_%' ORDER BY meta_key LIMIT 30
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 30, count( $actual ) );
		$last = $actual[ count( $actual ) - 1 ]->meta_key;
		$this->assertEquals( 'visible_meta_key_30', $last );

		$q = <<<'QUERY'
SELECT DISTINCT meta_key FROM wp_postmeta WHERE meta_key NOT BETWEEN '_' AND '_z' HAVING meta_key NOT LIKE CONCAT('\_', '%') ORDER BY meta_key LIMIT 30
QUERY;

		$result = $this->assertQuery( $q );

		$actual = $this->last_result;
		$this->assertEquals( 30, count( $actual ) );
		$last = $actual[ count( $actual ) - 1 ]->meta_key;
		$this->assertEquals( 'visible_meta_key_30', $last );
	}

	public function testCharLengthSimple() {
		$query = <<<'QUERY'
SELECT * FROM wp_options WHERE LENGTH(option_name) != CHAR_LENGTH(option_name)
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 0, count( $actual ) );
	}

	public function testSubstringSimple() {
		$query = <<<'QUERY'
SELECT SUBSTR(option_name, 1) ss1, SUBSTRING(option_name, 1) sstr1,
       SUBSTR(option_name, -2) es1, SUBSTRING(option_name, -2) estr1
FROM wp_options
WHERE SUBSTR(option_name, -2) !=  SUBSTRING(option_name, -2)
  OR  SUBSTR(option_name, 1) !=  SUBSTRING(option_name, 1)
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 0, count( $actual ) );
	}

	public function testSubstringIndex() {
		$query = <<<'QUERY'
SELECT SUBSTRING_INDEX('www.mysql.com', '.', 2) AS two_from_left,
       SUBSTRING_INDEX('www.mysql.com', '.', -2) AS two_from_right,
       SUBSTRING_INDEX('www.mysql.com', '.', 7) AS beyond_last,
       SUBSTRING_INDEX('nosuchdelim', '.', 3) AS no_match,
       SUBSTRING_INDEX('a--b--c', '--', -1) AS multi_char,
       SUBSTRING_INDEX('a.b.c', '.', 1.6) AS fractional_positive,
       SUBSTRING_INDEX('a.b.c', '.', -1.6) AS fractional_negative,
       SUBSTRING_INDEX('aaaaa', 'aa', -2) AS overlapping_multibyte,
       SUBSTRING_INDEX(BINARY 'aaaaa', 'aa', -2) AS overlapping_binary,
       SUBSTRING_INDEX(NULL, '.', 1) AS null_string,
       SUBSTRING_INDEX('a.b', NULL, 1) AS null_delimiter,
       SUBSTRING_INDEX('a.b', '.', NULL) AS null_count,
       SUBSTRING_INDEX('a.b', '.', 0) AS zero_count,
       SUBSTRING_INDEX('a.b', '', 1) AS empty_delimiter,
       SUBSTRING_INDEX('a.b.c', '.', '1.6') AS quoted_positive,
       SUBSTRING_INDEX('a.b.c', '.', '-1.6') AS quoted_negative,
       SUBSTRING_INDEX('a.b.c', '.', 18446744073709551616) AS huge_positive,
       SUBSTRING_INDEX('a.b.c', '.', -18446744073709551616) AS huge_negative,
       SUBSTRING_INDEX('a.b.c', '.', '18446744073709551616') AS huge_quoted,
       SUBSTRING_INDEX('www—mysql—com', '—', 2) AS utf8_delimiter,
       SUBSTRING_INDEX('AaA', 'a', 1) AS case_sensitive_match,
       SUBSTRING_INDEX('aXbXc', 'x', 2) AS case_sensitive_no_match,
       SUBSTRING_INDEX('a.b.c', '.', -5) AS negative_past_last,
       SUBSTRING_INDEX(BINARY 'a.b.c', '.', -5) AS negative_past_last_binary,
       SUBSTRING_INDEX(1.20, '.', -1) AS decimal_subject,
       SUBSTRING_INDEX(123456789012345.0, '.', 1) AS large_decimal_subject,
       SUBSTRING_INDEX(-1.20, '.', -1) AS signed_decimal_subject,
       SUBSTRING_INDEX((1.20), '.', -1) AS parenthesized_decimal_subject,
       SUBSTRING_INDEX('a1.20b1.20c', 1.20, -1) AS decimal_delimiter,
       SUBSTRING_INDEX('a.b.c', '.', 4294967296) AS huge_int_count,
       SUBSTRING_INDEX(BINARY 'a.b.c', '.', 4294967296) AS huge_int_count_binary,
       SUBSTRING_INDEX('a.b.c', '.', -4294967296) AS negative_huge_int_count,
       SUBSTRING_INDEX('a.b.c', '.', 2) AS int_count
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 'www.mysql', $actual[0]->two_from_left );
		$this->assertEquals( 'mysql.com', $actual[0]->two_from_right );
		$this->assertEquals( 'www.mysql.com', $actual[0]->beyond_last );
		$this->assertEquals( 'nosuchdelim', $actual[0]->no_match );
		$this->assertEquals( 'c', $actual[0]->multi_char );
		$this->assertSame( 'a.b', $actual[0]->fractional_positive );
		$this->assertSame( 'b.c', $actual[0]->fractional_negative );
		$this->assertSame( 'aaa', $actual[0]->overlapping_multibyte );
		$this->assertSame( 'aa', $actual[0]->overlapping_binary );
		$this->assertNull( $actual[0]->null_string );
		$this->assertNull( $actual[0]->null_delimiter );
		$this->assertNull( $actual[0]->null_count );
		$this->assertSame( '', $actual[0]->zero_count );
		$this->assertSame( '', $actual[0]->empty_delimiter );
		$this->assertSame( 'a', $actual[0]->quoted_positive );
		$this->assertSame( 'c', $actual[0]->quoted_negative );
		$this->assertSame( 'a.b.c', $actual[0]->huge_positive );
		$this->assertSame( 'a.b.c', $actual[0]->huge_negative );
		$this->assertSame( 'a.b.c', $actual[0]->huge_quoted );
		$this->assertSame( 'www—mysql', $actual[0]->utf8_delimiter );
		$this->assertSame( 'A', $actual[0]->case_sensitive_match );
		$this->assertSame( 'aXbXc', $actual[0]->case_sensitive_no_match );
		$this->assertSame( 'a.b.c', $actual[0]->negative_past_last );
		$this->assertSame( 'a.b.c', $actual[0]->negative_past_last_binary );
		$this->assertSame( '20', $actual[0]->decimal_subject );
		$this->assertSame( '123456789012345', $actual[0]->large_decimal_subject );
		$this->assertSame( '20', $actual[0]->signed_decimal_subject );
		$this->assertSame( '20', $actual[0]->parenthesized_decimal_subject );
		$this->assertSame( 'c', $actual[0]->decimal_delimiter );
		$this->assertSame( 'a.b.c', $actual[0]->huge_int_count );
		$this->assertSame( 'a.b.c', $actual[0]->huge_int_count_binary );
		$this->assertSame( 'a.b.c', $actual[0]->negative_huge_int_count );
		$this->assertSame( 'a.b', $actual[0]->int_count );
	}

	public function testSubstringIndexArgumentCount() {
		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( 'wrong number of arguments to function SUBSTRING_INDEX()' );
		$this->assertQuery( "SELECT SUBSTRING_INDEX('a.b', '.', 1, 2)" );
	}

	public function testSubstringIndexBinaryArguments() {
		$this->assertQuery(
			'CREATE TABLE wp_substring_index_probe (id INT PRIMARY KEY, bin_col VARBINARY(10), txt_col VARCHAR(10));'
		);
		$this->assertQuery(
			"INSERT INTO wp_substring_index_probe (id, bin_col, txt_col) VALUES (1, 'aaaaa', 'aaaaa');"
		);
		$query = <<<'QUERY'
SELECT SUBSTRING_INDEX(bin_col, 'aa', -2) AS binary_column,
       SUBSTRING_INDEX(wp_substring_index_probe.bin_col, 'aa', -2) AS qualified_binary_column,
       SUBSTRING_INDEX(txt_col, 'aa', -2) AS text_column,
       SUBSTRING_INDEX(CAST('aaaaa' AS BINARY), 'aa', -2) AS binary_cast_literal,
       SUBSTRING_INDEX(CAST(txt_col AS BINARY), 'aa', -2) AS binary_cast_column,
       SUBSTRING_INDEX(CAST(BINARY 'aaaaa' AS CHAR), 'aa', -2) AS cast_back_to_char,
       SUBSTRING_INDEX(CAST(bin_col AS CHAR), 'aa', -2) AS binary_column_cast_to_char,
       SUBSTRING_INDEX(_binary 'aaaaa', 'aa', -2) AS binary_introducer_literal,
       SUBSTRING_INDEX((BINARY 'aaaaa'), 'aa', -2) AS parenthesized_binary,
       SUBSTRING_INDEX(CONVERT('aaaaa' USING binary), 'aa', -2) AS convert_using_binary,
       SUBSTRING_INDEX(CONVERT('aaaaa' USING utf8mb4), 'aa', -2) AS convert_using_utf8mb4,
       SUBSTRING_INDEX(SUBSTRING_INDEX(BINARY 'aaaaa', '.', 1), 'aa', -2) AS nested_binary,
       SUBSTRING_INDEX(SUBSTRING_INDEX('aaaaa', '.', 1), 'aa', -2) AS nested_text,
       SUBSTRING_INDEX(SUBSTRING_INDEX(CAST(BINARY 'aaaaa' AS CHAR), '.', 1), 'aa', -2) AS nested_cast_back_to_char,
       SUBSTRING_INDEX(SUBSTRING_INDEX(bin_col, '.', 1), 'aa', -2) AS nested_binary_column,
       SUBSTRING_INDEX(SUBSTRING_INDEX(txt_col, '.', 1), 'aa', -2) AS nested_text_column
FROM wp_substring_index_probe
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertSame( 'aa', $actual[0]->binary_column );
		$this->assertSame( 'aa', $actual[0]->qualified_binary_column );
		$this->assertSame( 'aaa', $actual[0]->text_column );
		$this->assertSame( 'aa', $actual[0]->binary_cast_literal );
		$this->assertSame( 'aa', $actual[0]->binary_cast_column );
		$this->assertSame( 'aaa', $actual[0]->cast_back_to_char );
		$this->assertSame( 'aaa', $actual[0]->binary_column_cast_to_char );
		$this->assertSame( 'aa', $actual[0]->binary_introducer_literal );
		$this->assertSame( 'aa', $actual[0]->parenthesized_binary );
		$this->assertSame( 'aa', $actual[0]->convert_using_binary );
		$this->assertSame( 'aaa', $actual[0]->convert_using_utf8mb4 );
		$this->assertSame( 'aa', $actual[0]->nested_binary );
		$this->assertSame( 'aaa', $actual[0]->nested_text );
		$this->assertSame( 'aaa', $actual[0]->nested_cast_back_to_char );
		$this->assertSame( 'aa', $actual[0]->nested_binary_column );
		$this->assertSame( 'aaa', $actual[0]->nested_text_column );
	}

	public function testSubstringIndexDomainExtraction() {
		$this->assertQuery(
			"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('_substring_index_probe', 'https://example.com/a?x=1', 'no');"
		);
		$query = <<<'QUERY'
SELECT DISTINCT SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(option_value, '/', 3), '://', -1), '/', 1) AS domain
FROM wp_options WHERE option_name = '_substring_index_probe'
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 1, count( $actual ) );
		$this->assertEquals( 'example.com', $actual[0]->domain );
	}

	public function testCharLengthComplex() {
		$query = <<<'QUERY'
SELECT option_name,
       CHAR_LENGTH(
				CASE WHEN option_name LIKE '\_site\_transient\_%'
				     THEN '_site_transient_'
                     WHEN option_name LIKE '\_transient\_%'
				     THEN '_transient_'
				     ELSE '' END
			) prefix_length,

       SUBSTR(option_name, CHAR_LENGTH(
				CASE WHEN option_name LIKE '\_site\_transient\_%'
				     THEN '_site_transient_'
                     WHEN option_name LIKE '\_transient\_%'
				     THEN '_transient_'
				     ELSE '' END
			) + 1) suffix
FROM wp_options
WHERE option_name LIKE '\_%transient\_%'
AND option_name NOT LIKE '%\_transient\_timeout\_%'
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 6, count( $actual ) );
		foreach ( $actual as $row ) {
			self::assertTrue( str_ends_with( $row->option_name, '_' . $row->suffix ) );
		}
	}

	public function testAllTransients() {
		$this->assertQuery(
			"SELECT * FROM wp_options WHERE option_name LIKE '\_%transient\_%'"
		);
		$actual = $this->last_result;
		$this->assertEquals( 12, count( $actual ) );
	}

	public function testExpiredTransients() {
		$query = <<<'QUERY'
SELECT a.option_id, a.option_name, a.option_value as option_content, a.autoload, b.option_value as option_timeout,
       UNIX_TIMESTAMP() - b.option_value as age,
       CONCAT (
			CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				THEN '_site_transient_timeout_'
				ELSE '_transient_timeout_'
			END,
			SUBSTRING(a.option_name, CHAR_LENGTH(
				CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				   THEN '_site_transient_'
				   ELSE '_transient_'
				END
			) + 1)) AS timeout_name


  FROM wp_options a LEFT JOIN wp_options b ON b.option_name =
		CONCAT(
			CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				THEN '_site_transient_timeout_'
				ELSE '_transient_timeout_'
			END
			,
			SUBSTRING(a.option_name, CHAR_LENGTH(
				CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				   THEN '_site_transient_'
				   ELSE '_transient_'
				END
			) + 1)
		)
		WHERE (a.option_name LIKE '\_transient\_%' OR a.option_name LIKE '\_site\_transient\_%')
		AND a.option_name NOT LIKE '%\_transient\_timeout\_%'
		AND b.option_value < UNIX_TIMESTAMP()
QUERY;

		$this->assertQuery( $query );
		$actual = $this->last_result;
		$this->assertEquals( 4, count( $actual ) );
		foreach ( $actual as $row ) {
			self::assertLessThan( time(), $row->option_timeout );
		}
	}

	public function testDeleteExpiredNonSiteTransients() {

		$now = time();

		/* option.php: delete_expired_transients is the source of this query. */
		$query = <<<'QUERY'
DELETE a, b FROM wp_options a, wp_options b
WHERE a.option_name LIKE '\_transient\_%'
AND a.option_name NOT LIKE '\_transient\_timeout_%'
AND b.option_name = CONCAT( '_transient_timeout_', SUBSTRING( a.option_name, 12 ) )
AND b.option_value < UNIX_TIMESTAMP()
QUERY;
		$this->assertQuery( $query );

		/* are the expired transients gone? */
		$query = <<<'QUERY'
SELECT a.option_id, a.option_name, a.option_value as option_content,
       a.autoload, b.option_value as option_timeout,
       UNIX_TIMESTAMP() - b.option_value as age,
      CONCAT (
			CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				THEN '_site_transient_timeout_'
				ELSE '_transient_timeout_'
			END,
			SUBSTRING(a.option_name, CHAR_LENGTH(
				CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				   THEN '_site_transient_'
				   ELSE '_transient_'
				END
			) + 1)) AS timeout_name


  FROM wp_options a LEFT JOIN wp_options b ON b.option_name =
		CONCAT(
			CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				THEN '_site_transient_timeout_'
				ELSE '_transient_timeout_'
			END
			,
			SUBSTRING(a.option_name, CHAR_LENGTH(
				CASE WHEN a.option_name LIKE '\_site\_transient\_%'
				   THEN '_site_transient_'
				   ELSE '_transient_'
				END
			) + 1)
		)
		WHERE (a.option_name LIKE '\_transient\_%' OR a.option_name LIKE '\_site\_transient\_%')
		AND a.option_name NOT LIKE '%\_transient\_timeout\_%'
QUERY;

		$this->assertQuery( $query );
		$actual          = $this->last_result;
		$count_unexpired = 0;
		foreach ( $actual as $row ) {
			if ( str_starts_with( $row->option_name, '_transient' ) ) {
				++$count_unexpired;
				$this->assertGreaterThan( $now, $row->option_timeout );
			}
		}
		$this->assertEquals( 1, $count_unexpired );
	}

	public function testUserCountsByRole() {
		/* commas appear after the LIKE term sometimes, as here. */
		$query = <<<'QUERY'
SELECT COUNT(NULLIF(`meta_value` LIKE '%\"administrator\"%', false)),
       COUNT(NULLIF(`meta_value` LIKE '%\"editor\"%', false)),
       COUNT(NULLIF(`meta_value` LIKE '%\"author\"%', false)),
       COUNT(NULLIF(`meta_value` LIKE '%\"contributor\"%', false)),
       COUNT(NULLIF(`meta_value` LIKE '%\"subscriber\"%', false)),
       COUNT(NULLIF(`meta_value` = 'a:0:{}', false)),
       COUNT(*)
FROM wp_usermeta
INNER JOIN wp_users ON user_id = ID
WHERE meta_key = 'wp_capabilities'

QUERY;
		$this->assertQuery( $query );
	}

	public function testTranscendental() {
		$this->markTestIncomplete( 'For some reason sqlite\'s transcendental functions are missing.' );
		$this->assertQuery( 'SELECT 2.0, SQRT(2.0) sqr, SIN(0.5) s;' );
	}

	public function testRecoverSerialized() {

		$obj                  = array(
			'this' => 'that',
			'that' => array( 'the', 'other', 'thing' ),
			'two'  => 2,
			2      => 'two',
			'pi'   => pi(),
			'moo'  => "Mrs O'Leary's cow!",
		);
		$option_name          = 'serialized_option';
		$option_value         = serialize( $obj );
		$option_value_escaped = $this->engine->get_connection()->quote( $option_value );
		/* Note well: this is heredoc not nowdoc */
		$insert = <<<QUERY
		INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`)
		VALUES ('$option_name', $option_value_escaped, 'yes')
		ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`),
		                        `option_value` = VALUES(`option_value`),
		                        `autoload` = VALUES(`autoload`)
QUERY;

		$this->assertQuery( $insert );
		$get = <<<QUERY
		SELECT * FROM wp_options WHERE option_name = '$option_name';
QUERY;
		$this->assertQuery( $get );

		$actual           = $this->last_result;
		$retrieved_name   = $actual[0]->option_name;
		$retrieved_string = $actual[0]->option_value;
		$this->assertEquals( $option_value, $retrieved_string );
		$unserialized = unserialize( $retrieved_string );
		$this->assertEquals( $obj, $unserialized );

		++$obj ['two'];
		$obj ['pi']          *= 2;
		$option_value         = serialize( $obj );
		$option_value_escaped = $this->engine->get_connection()->quote( $option_value );
		/* Note well: this is heredoc not nowdoc */
		$insert = <<<QUERY
		INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`)
		VALUES ('$option_name', $option_value_escaped, 'yes')
		ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`),
		                        `option_value` = VALUES(`option_value`),
		                        `autoload` = VALUES(`autoload`)
QUERY;

		$this->assertQuery( $insert );
		$get = <<<QUERY
		SELECT * FROM wp_options WHERE option_name = '$option_name';
QUERY;
		$this->assertQuery( $get );

		$actual           = $this->last_result;
		$retrieved_string = $actual[0]->option_value;
		$this->assertEquals( $option_value, $retrieved_string );
		$unserialized = unserialize( $retrieved_string );
		$this->assertEquals( $obj, $unserialized );
	}

	public function testOnDuplicateKey() {
		$this->assertQuery(
			'CREATE TABLE `test` (
				`id` INT PRIMARY KEY,
				`text` VARCHAR(255)
			);'
		);
		// The order is deliberate to test that the query works with the keys in any order.
		$this->assertQuery(
			'INSERT INTO test (`text`, `id`)
			VALUES ("test", 1)
			ON DUPLICATE KEY UPDATE `text` = "test1"'
		);
	}
	public function testOnDuplicateKeyWithUnnamedKeys() {
		$this->assertQuery(
			'CREATE TABLE `test` (
				`id` INT,
				`name` VARCHAR(255),
				`other` VARCHAR(255),
				PRIMARY KEY (id),
				UNIQUE KEY (name)
			);'
		);
		// The order is deliberate to test that the query works with the keys in any order.
		$this->assertQuery(
			'INSERT INTO test (id, `name`, other)
			VALUES (1, "name", "test")
			ON DUPLICATE KEY UPDATE `other` = values(other)'
		);
	}

	public function testOnCreateTableIfNotExistsWithIndexAdded() {
		$this->assertQuery(
			'CREATE TABLE IF not EXISTS `test` (
				`id` INT,
				`name` VARCHAR(255),
				`other` VARCHAR(255),
				PRIMARY KEY (id),
				UNIQUE KEY (name)
			);'
		);
		$this->assertQuery(
			'CREATE TABLE if   NOT   ExisTS `test` (
				`id` INT,
				`name` VARCHAR(255),
				`other` VARCHAR(255),
				PRIMARY KEY (id),
				UNIQUE KEY (name)
			);'
		);
	}

	public function testShowColumns() {
		$this->assertQuery(
			'
			CREATE TABLE t (
				id INT PRIMARY KEY,
				name VARCHAR(255) NOT NULL,
				age INT DEFAULT 0,
				created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
				updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				deleted_at TIMESTAMP DEFAULT NULL,
				CONSTRAINT name_unique UNIQUE (name),
				INDEX name_index (name)
			);
		'
		);

		$query = 'SHOW COLUMNS FROM t';
		$this->assertQuery( $query );

		$actual = $this->last_result;
		$this->assertCount( 6, $actual );
		foreach ( $actual as $row ) {
			$this->assertIsObject( $row );
			$this->assertTrue( property_exists( $row, 'Field' ) );
			$this->assertTrue( property_exists( $row, 'Type' ) );
			$this->assertTrue( property_exists( $row, 'Null' ) );
			$this->assertTrue( ( 'NO' === $row->Null ) || ( 'YES' === $row->Null ) );
			$this->assertTrue( property_exists( $row, 'Key' ) );
			$this->assertTrue( property_exists( $row, 'Default' ) );
		}
	}

	private function assertQuery( $sql ) {
		$statement = $this->engine->query( $sql, PDO::FETCH_OBJ );
		if ( $statement->columnCount() > 0 ) {
			$this->last_result = $statement->fetchAll();
		} else {
			$this->last_result = $statement->rowCount();
		}
		$retval = $this->last_result;
		$this->assertNotFalse( $retval );
		return $retval;
	}
}
