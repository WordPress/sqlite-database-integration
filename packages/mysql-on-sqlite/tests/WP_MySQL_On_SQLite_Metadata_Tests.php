<?php

use PHPUnit\Framework\TestCase;

class WP_MySQL_On_SQLite_Metadata_Tests extends TestCase {
	/** @var WP_MySQL_On_SQLite */
	private $engine;

	/** @var PDO */
	private $sqlite;

	/** @var mixed */
	private $last_result;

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
	}

	public function testCountTables() {
		$this->assertQuery( 'CREATE TABLE t1 (id INT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT)' );

		$result = $this->assertQuery( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'wp'" );
		$this->assertEquals( array( (object) array( 'COUNT(*)' => '2' ) ), $result );

		$result = $this->assertQuery( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'other'" );
		$this->assertEquals( array( (object) array( 'COUNT(*)' => '0' ) ), $result );
	}

	public function testInformationSchemaTables() {
		$this->assertQuery(
			'
			CREATE TABLE t (id INT PRIMARY KEY, name TEXT, age INT)
		'
		);

		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE TABLE_NAME = 't'" );
		$this->assertCount( 1, $result );
		$this->assertRegExp( '/\d\d\d\d-\d\d-\d\d \d\d:\d\d:\d\d/', $result[0]->CREATE_TIME );
		$this->assertEquals(
			array(
				'TABLE_CATALOG'   => 'def',
				'TABLE_SCHEMA'    => 'wp',
				'TABLE_NAME'      => 't',
				'TABLE_TYPE'      => 'BASE TABLE',
				'ENGINE'          => 'InnoDB',
				'VERSION'         => '10',
				'ROW_FORMAT'      => 'Dynamic',
				'TABLE_ROWS'      => '0',
				'AVG_ROW_LENGTH'  => '0',
				'DATA_LENGTH'     => '0',
				'MAX_DATA_LENGTH' => '0',
				'INDEX_LENGTH'    => '0',
				'DATA_FREE'       => '0',
				'AUTO_INCREMENT'  => null,
				'CREATE_TIME'     => $result[0]->CREATE_TIME,
				'UPDATE_TIME'     => null,
				'CHECK_TIME'      => null,
				'TABLE_COLLATION' => 'utf8mb4_0900_ai_ci',
				'CHECKSUM'        => null,
				'CREATE_OPTIONS'  => '',
				'TABLE_COMMENT'   => '',
			),
			(array) $result[0]
		);

		$result = $this->assertQuery(
			"SELECT
				table_name as 'name',
				engine AS 'engine',
				CAST( data_length / 1024 / 1024 AS UNSIGNED ) AS 'data'
			FROM INFORMATION_SCHEMA.TABLES
			WHERE TABLE_NAME = 't'
			ORDER BY name ASC"
		);

		$this->assertEquals(
			array(
				'name'   => 't',
				'engine' => 'InnoDB',
				'data'   => '0',
			),
			(array) $result[0]
		);
	}

	public function testInformationSchemaQueryHidesSqliteSystemTables() {
		/**
		 * By default, system tables are not returned.
		 */
		$result = $this->assertQuery( "SELECT * FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_NAME = 'sqlite_sequence'" );
		$this->assertEquals( 0, count( $result ) );
	}

	public function testInfromationSchemaCharacterSets(): void {
		$result = $this->assertQuery( 'SELECT * FROM INFORMATION_SCHEMA.CHARACTER_SETS ORDER BY CHARACTER_SET_NAME' );
		$this->assertEquals(
			array(
				(object) array(
					'CHARACTER_SET_NAME'   => 'binary',
					'DEFAULT_COLLATE_NAME' => 'binary',
					'DESCRIPTION'          => 'Binary pseudo charset',
					'MAXLEN'               => '1',
				),
				(object) array(
					'CHARACTER_SET_NAME'   => 'utf8',
					'DEFAULT_COLLATE_NAME' => 'utf8_general_ci',
					'DESCRIPTION'          => 'UTF-8 Unicode',
					'MAXLEN'               => '3',
				),
				(object) array(
					'CHARACTER_SET_NAME'   => 'utf8mb4',
					'DEFAULT_COLLATE_NAME' => 'utf8mb4_0900_ai_ci',
					'DESCRIPTION'          => 'UTF-8 Unicode',
					'MAXLEN'               => '4',
				),
			),
			$result
		);
	}

	public function testInfromationSchemaCollations(): void {
		$result = $this->assertQuery( 'SELECT * FROM INFORMATION_SCHEMA.COLLATIONS ORDER BY COLLATION_NAME' );
		$this->assertEquals(
			array(
				(object) array(
					'COLLATION_NAME'     => 'binary',
					'CHARACTER_SET_NAME' => 'binary',
					'ID'                 => '63',
					'IS_DEFAULT'         => 'Yes',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '1',
					'PAD_ATTRIBUTE'      => 'NO PAD',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8_bin',
					'CHARACTER_SET_NAME' => 'utf8',
					'ID'                 => '83',
					'IS_DEFAULT'         => '',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '1',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8_general_ci',
					'CHARACTER_SET_NAME' => 'utf8',
					'ID'                 => '33',
					'IS_DEFAULT'         => 'Yes',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '1',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8_unicode_ci',
					'CHARACTER_SET_NAME' => 'utf8',
					'ID'                 => '192',
					'IS_DEFAULT'         => '',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '8',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8mb4_0900_ai_ci',
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'ID'                 => '255',
					'IS_DEFAULT'         => 'Yes',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '0',
					'PAD_ATTRIBUTE'      => 'NO PAD',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8mb4_bin',
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'ID'                 => '46',
					'IS_DEFAULT'         => '',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '1',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8mb4_unicode_520_ci',
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'ID'                 => '246',
					'IS_DEFAULT'         => '',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '8',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
				(object) array(
					'COLLATION_NAME'     => 'utf8mb4_unicode_ci',
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'ID'                 => '224',
					'IS_DEFAULT'         => '',
					'IS_COMPILED'        => 'Yes',
					'SORTLEN'            => '8',
					'PAD_ATTRIBUTE'      => 'PAD SPACE',
				),
			),
			$result
		);
	}

	public function testUseStatement() {
		$this->assertQuery( 'CREATE TABLE tables (ENGINE TEXT)' );
		$this->assertQuery( "INSERT INTO tables (ENGINE) VALUES ('test')" );

		$this->assertQuery( 'USE wp' );
		$result = $this->assertQuery( 'SELECT * FROM tables' );
		$this->assertSame( 'test', $result[0]->ENGINE );

		$this->assertQuery( 'USE information_schema' );
		$result = $this->assertQuery( 'SELECT * FROM tables' );
		$this->assertSame( 'InnoDB', $result[0]->ENGINE );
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

	public function testAnalyzeTable() {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );

		// A good table.
		$result = $this->assertQuery( 'ANALYZE TABLE t1' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'analyze',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// A missing table.
		$result = $this->assertQuery( 'ANALYZE TABLE missing' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'analyze',
					'Msg_type' => 'Error',
					'Msg_text' => "Table 'missing' doesn't exist",
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'analyze',
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$result
		);
	}

	public function testCheckTable() {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		// A good table.
		$result = $this->assertQuery( 'CHECK TABLE t1' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// Multiple tables.
		$result = $this->assertQuery( 'CHECK TABLE t1, t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.t2',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		/**
		 * With SQLite < 3.33.0, the integrity check operation doesn't throw
		 * an error for missing tables. Let's reflect this in the assertions.
		 */
		$is_strict_integrity_check_supported = version_compare( $this->engine->get_sqlite_version(), '3.33.0', '>=' );

		// A missing table.
		$result   = $this->assertQuery( 'CHECK TABLE missing' );
		$expected = array(
			(object) array(
				'Table'    => 'wp.missing',
				'Op'       => 'check',
				'Msg_type' => 'Error',
				'Msg_text' => "Table 'missing' doesn't exist",
			),
			(object) array(
				'Table'    => 'wp.missing',
				'Op'       => 'check',
				'Msg_type' => 'status',
				'Msg_text' => 'Operation failed',
			),
		);

		if ( ! $is_strict_integrity_check_supported ) {
			$expected = array(
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			);
		}

		$this->assertEquals( $expected, $result );

		// One good and one missing table.
		$result   = $this->assertQuery( 'CHECK TABLE t1, missing' );
		$expected = array(
			(object) array(
				'Table'    => 'wp.t1',
				'Op'       => 'check',
				'Msg_type' => 'status',
				'Msg_text' => 'OK',
			),
			(object) array(
				'Table'    => 'wp.missing',
				'Op'       => 'check',
				'Msg_type' => 'Error',
				'Msg_text' => "Table 'missing' doesn't exist",
			),
			(object) array(
				'Table'    => 'wp.missing',
				'Op'       => 'check',
				'Msg_type' => 'status',
				'Msg_text' => 'Operation failed',
			),
		);

		if ( ! $is_strict_integrity_check_supported ) {
			$expected = array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'check',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			);
		}

		$this->assertEquals( $expected, $result );
	}

	public function testOptimizeTable() {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		// A good table.
		$result = $this->assertQuery( 'OPTIMIZE TABLE t1' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// Multiple tables.
		$result = $this->assertQuery( 'OPTIMIZE TABLE t1, t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.t2',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// A missing table.
		$this->assertQuery( 'OPTIMIZE TABLE missing' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'optimize',
					'Msg_type' => 'Error',
					'Msg_text' => "Table 'missing' doesn't exist",
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$this->last_result
		);

		// One good and one missing table.
		$result = $this->assertQuery( 'OPTIMIZE TABLE t1, missing' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'optimize',
					'Msg_type' => 'Error',
					'Msg_text' => "Table 'missing' doesn't exist",
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'optimize',
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$result
		);
	}

	/**
	 * @dataProvider data_rebuild_operations_and_table_types
	 */
	public function testAdministrationWithFailedRecreation( string $operation, bool $temporary ): void {
		$this->assertQuery( 'CREATE ' . ( $temporary ? 'TEMPORARY ' : '' ) . 'TABLE t (id INT, name TEXT)' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'a'), (2, 'b')" );

		// Make recreating the table fail, as its information schema names a column that doesn't exist.
		$columns_table = $temporary ? '_wp_sqlite_mysql_information_schema_tmp_columns' : '_wp_sqlite_mysql_information_schema_columns';
		$this->sqlite->exec( "UPDATE $columns_table SET column_name = 'title' WHERE table_name = 't' AND column_name = 'name'" );
		$schema = $this->getSqliteSchema();
		$data   = $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC );

		// The error from SQLite is reported, not a missing table.
		$result = $this->assertQuery( "$operation TABLE t" );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t',
					'Op'       => strtolower( $operation ),
					'Msg_type' => 'Error',
					'Msg_text' => 'SQLSTATE[HY000]: General error: 1 no such column: title',
				),
				(object) array(
					'Table'    => 'wp.t',
					'Op'       => strtolower( $operation ),
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$result
		);
		$this->assertSame( $schema, $this->getSqliteSchema() );
		$this->assertSame( $data, $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC ) );
	}

	public function testRepairTable() {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT, name TEXT)' );

		// A good table.
		$result = $this->assertQuery( 'REPAIR TABLE t1' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// Multiple tables.
		$result = $this->assertQuery( 'REPAIR TABLE t1, t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.t2',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
			),
			$result
		);

		// A missing table.
		$result = $this->assertQuery( 'REPAIR TABLE missing' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'repair',
					'Msg_type' => 'Error',
					'Msg_text' => "Table 'missing' doesn't exist",
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$result
		);

		// One good and one missing table.
		$result = $this->assertQuery( 'REPAIR TABLE t1, missing' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'    => 'wp.t1',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'OK',
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'repair',
					'Msg_type' => 'Error',
					'Msg_text' => "Table 'missing' doesn't exist",
				),
				(object) array(
					'Table'    => 'wp.missing',
					'Op'       => 'repair',
					'Msg_type' => 'status',
					'Msg_text' => 'Operation failed',
				),
			),
			$result
		);
	}

	/**
	 * @dataProvider data_rebuild_operations_and_table_types
	 */
	public function testAdministrationRollsBackFailedDrop( string $operation, bool $temporary ): void {
		$this->assertQuery( 'CREATE ' . ( $temporary ? 'TEMPORARY ' : '' ) . 'TABLE t (id INT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'a'), (2, 'b')" );
		$schema = $this->getSqliteSchema();
		$data   = $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC );

		// SQLite can't drop a table while another statement is still reading.
		$read = $this->sqlite->query( 'SELECT * FROM t' );
		$read->fetch();

		// Repeated failures must not leave copies of the table behind.
		for ( $i = 0; $i < 2; ++$i ) {
			$result = $this->assertQuery( "$operation TABLE t" );
			$this->assertCount( 2, $result );
			$this->assertStringContainsString( 'database table is locked', $result[0]->Msg_text );
			$this->assertSame( 'Operation failed', $result[1]->Msg_text );
			$this->assertSame( $schema, $this->getSqliteSchema() );
			$this->assertSame( $data, $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC ) );
		}
	}

	/**
	 * @dataProvider data_rebuild_operations_and_table_types
	 */
	public function testAdministrationRollsBackFailedIndexRecreation( string $operation, bool $temporary ): void {
		$this->assertQuery(
			'CREATE ' . ( $temporary ? 'TEMPORARY ' : '' ) . 'TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT, UNIQUE KEY u (name), KEY k (id)) AUTO_INCREMENT = 100'
		);

		// These values fit the existing binary index but conflict when its NOCASE definition is restored.
		$this->sqlite->exec( 'DROP INDEX t__u' );
		$this->sqlite->exec( 'CREATE UNIQUE INDEX t__u ON t (name COLLATE BINARY)' );
		$this->sqlite->exec( "INSERT INTO t VALUES (1, 'a'), (2, 'A')" );
		$schema         = $this->getSqliteSchema();
		$data           = $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC );
		$sequence_table = $temporary ? 'temp.sqlite_sequence' : 'main.sqlite_sequence';
		$sequence       = $this->sqlite->query( "SELECT seq FROM $sequence_table WHERE name = 't'" )->fetchColumn();

		$result = $this->assertQuery( "$operation TABLE t" );
		$this->assertCount( 2, $result );
		$this->assertStringContainsString( 'UNIQUE constraint failed', $result[0]->Msg_text );
		$this->assertSame( 'Operation failed', $result[1]->Msg_text );
		$this->assertSame( $schema, $this->getSqliteSchema() );
		$this->assertSame( $data, $this->sqlite->query( 'SELECT rowid, * FROM t ORDER BY rowid' )->fetchAll( PDO::FETCH_ASSOC ) );
		$this->assertSame( $sequence, $this->sqlite->query( "SELECT seq FROM $sequence_table WHERE name = 't'" )->fetchColumn() );
	}

	/**
	 * @dataProvider data_rebuild_operations_and_transactions
	 */
	public function testAdministrationKeepsSuccessfulRebuilds( string $operation, bool $in_transaction ): void {
		$this->assertQuery( 'CREATE TABLE good_before (id INT, KEY k (id))' );
		$this->assertQuery( 'CREATE TABLE bad (id INT)' );
		$this->assertQuery( 'CREATE TABLE good_after (id INT, KEY k (id))' );
		$this->assertQuery( 'INSERT INTO bad VALUES (NULL)' );
		$this->sqlite->exec( "UPDATE _wp_sqlite_mysql_information_schema_columns SET is_nullable = 'NO' WHERE table_name = 'bad'" );

		// Rebuilding the good tables must restore their missing indexes.
		$this->sqlite->exec( 'DROP INDEX good_before__k' );
		$this->sqlite->exec( 'DROP INDEX good_after__k' );
		if ( $in_transaction ) {
			$this->assertQuery( 'START TRANSACTION' );
			$this->assertQuery( 'INSERT INTO good_before VALUES (1)' );
		}

		$result = $this->assertQuery( "$operation TABLE good_before, bad, good_after" );
		$this->assertSame( array( 'wp.good_before', 'wp.bad', 'wp.bad', 'wp.good_after' ), array_column( $result, 'Table' ) );
		$this->assertSame( array( 'status', 'Error', 'status', 'status' ), array_column( $result, 'Msg_type' ) );
		$this->assertSame( 'OK', $result[0]->Msg_text );
		$this->assertStringContainsString( 'NOT NULL constraint failed', $result[1]->Msg_text );
		$this->assertSame( 'Operation failed', $result[2]->Msg_text );
		$this->assertSame( 'OK', $result[3]->Msg_text );
		$this->assertSame(
			array( 'good_after__k', 'good_before__k' ),
			$this->sqlite->query( "SELECT name FROM sqlite_master WHERE type = 'index' AND name IN ('good_before__k', 'good_after__k') ORDER BY name" )->fetchAll( PDO::FETCH_COLUMN )
		);
		$this->assertSame( array( null ), $this->sqlite->query( 'SELECT id FROM bad' )->fetchAll( PDO::FETCH_COLUMN ) );
		$this->assertSame( array(), $this->sqlite->query( "SELECT name FROM sqlite_master WHERE name GLOB '_wp_sqlite_tmp_*'" )->fetchAll( PDO::FETCH_COLUMN ) );

		// MySQL commits before table administration, so only check the committed result.
		if ( $in_transaction ) {
			$this->assertQuery( 'COMMIT' );
			$this->assertEquals( array( (object) array( 'id' => '1' ) ), $this->assertQuery( 'SELECT id FROM good_before' ) );
		}
		$this->assertFalse( $this->engine->inTransaction() );
	}

	public function data_rebuild_operations_and_table_types(): array {
		return array(
			'optimize permanent' => array( 'OPTIMIZE', false ),
			'optimize temporary' => array( 'OPTIMIZE', true ),
			'repair permanent'   => array( 'REPAIR', false ),
			'repair temporary'   => array( 'REPAIR', true ),
		);
	}

	public function data_rebuild_operations_and_transactions(): array {
		return array(
			'optimize autocommit'  => array( 'OPTIMIZE', false ),
			'optimize transaction' => array( 'OPTIMIZE', true ),
			'repair autocommit'    => array( 'REPAIR', false ),
			'repair transaction'   => array( 'REPAIR', true ),
		);
	}

	public function testShowCollation(): void {
		// Simple.
		$this->assertQuery( 'SHOW COLLATION' );
		$actual = $this->last_result;
		$this->assertCount( 8, $actual );
		$this->assertEquals( 'binary', $actual[0]->Collation );
		$this->assertEquals( 'utf8_bin', $actual[1]->Collation );
		$this->assertEquals( 'utf8_general_ci', $actual[2]->Collation );
		$this->assertEquals( 'utf8_unicode_ci', $actual[3]->Collation );
		$this->assertEquals( 'utf8mb4_bin', $actual[4]->Collation );
		$this->assertEquals( 'utf8mb4_unicode_ci', $actual[5]->Collation );
		$this->assertEquals( 'utf8mb4_unicode_520_ci', $actual[6]->Collation );
		$this->assertEquals( 'utf8mb4_0900_ai_ci', $actual[7]->Collation );

		// With LIKE clause.
		$this->assertQuery( "SHOW COLLATION LIKE 'utf8%'" );
		$actual = $this->last_result;
		$this->assertCount( 7, $actual );
		$this->assertEquals( 'utf8_bin', $actual[0]->Collation );
		$this->assertEquals( 'utf8_general_ci', $actual[1]->Collation );
		$this->assertEquals( 'utf8_unicode_ci', $actual[2]->Collation );
		$this->assertEquals( 'utf8mb4_bin', $actual[3]->Collation );

		// With WHERE clause.
		$this->assertQuery( "SHOW COLLATION WHERE Collation = 'utf8_bin'" );
		$actual = $this->last_result;
		$this->assertCount( 1, $actual );
		$this->assertEquals( 'utf8_bin', $actual[0]->Collation );
	}

	public function testShowDatabases(): void {
		// Simple.
		$this->assertQuery( 'SHOW DATABASES' );
		$actual = $this->last_result;
		$this->assertEquals(
			array(
				(object) array( 'Database' => 'information_schema' ),
				(object) array( 'Database' => 'wp' ),
			),
			$actual
		);

		// With LIKE clause.
		$this->assertQuery( 'SHOW DATABASES LIKE "w%"' );
		$actual = $this->last_result;
		$this->assertEquals(
			array( (object) array( 'Database' => 'wp' ) ),
			$actual
		);

		// With WHERE clause.
		$this->assertQuery( 'SHOW DATABASES WHERE `Database` = "wp"' );
		$actual = $this->last_result;
		$this->assertEquals(
			array( (object) array( 'Database' => 'wp' ) ),
			$actual
		);
	}

	public function testShowTableSchemas(): void {
		$this->assertQuery( 'SHOW SCHEMAS' );

		$actual = $this->last_result;
		$this->assertEquals(
			array(
				(object) array( 'Database' => 'information_schema' ),
				(object) array( 'Database' => 'wp' ),
			),
			$actual
		);

		// With LIKE clause.
		$this->assertQuery( 'SHOW DATABASES LIKE "inf%"' );
		$actual = $this->last_result;
		$this->assertEquals(
			array( (object) array( 'Database' => 'information_schema' ) ),
			$actual
		);

		// With WHERE clause.
		$this->assertQuery( 'SHOW DATABASES WHERE `Database` = "information_schema"' );
		$actual = $this->last_result;
		$this->assertEquals(
			array( (object) array( 'Database' => 'information_schema' ) ),
			$actual
		);
	}

	public function testShowTableStatus() {
		$this->assertQuery( 'CREATE TABLE t ( comment_author TEXT, comment_content TEXT )' );

		$this->assertQuery(
			"INSERT INTO t ( comment_author, comment_content ) VALUES ( 'PhpUnit', 'Testing' )"
		);

		$this->assertQuery(
			"INSERT INTO t ( comment_author, comment_content ) VALUES  ( 'PhpUnit0', 'Testing0' ), ( 'PhpUnit1', 'Testing1' ), ( 'PhpUnit2', 'Testing2' )"
		);

		$this->assertTableEmpty( 't', false );
		$results = $this->assertQuery( 'SHOW TABLE STATUS FROM wp' );

		$this->assertEquals(
			array(
				(object) array(
					'Name'            => 't',
					'Engine'          => 'InnoDB',
					'Version'         => '10',
					'Row_format'      => 'Dynamic',
					'Rows'            => '0',
					'Avg_row_length'  => '0',
					'Data_length'     => '0',
					'Max_data_length' => '0',
					'Index_length'    => '0',
					'Data_free'       => '0',
					'Auto_increment'  => null,
					'Create_time'     => $results[0]->Create_time,
					'Update_time'     => null,
					'Check_time'      => null,
					'Collation'       => 'utf8mb4_0900_ai_ci',
					'Checksum'        => null,
					'Create_options'  => '',
					'Comment'         => '',
				),
			),
			$results
		);
	}

	public function testInformationSchemaTablesAutoIncrement(): void {
		// A non-AUTO_INCREMENT table reports NULL.
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT)' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE table_name = 'plain'" );
		$this->assertSame( null, $result[0]->AUTO_INCREMENT );

		// A fresh AUTO_INCREMENT table reports 1.
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE table_name = 't'" );
		$this->assertSame( '1', $result[0]->AUTO_INCREMENT );

		// After inserts, the sequence advances.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a'), ('b'), ('c')" );
		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE table_name = 't'" );
		$this->assertSame( '4', $result[0]->AUTO_INCREMENT );

		// DELETE preserves the counter.
		$this->assertQuery( 'DELETE FROM t' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE table_name = 't'" );
		$this->assertSame( '4', $result[0]->AUTO_INCREMENT );

		// TRUNCATE resets the counter.
		$this->assertQuery( 'TRUNCATE TABLE t' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.tables WHERE table_name = 't'" );
		$this->assertSame( '1', $result[0]->AUTO_INCREMENT );
	}

	public function testInformationSchemaTablesFilterByAutoIncrement(): void {
		$this->assertQuery( 'CREATE TABLE low (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE high (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT)' );
		$this->assertQuery( "INSERT INTO low (name) VALUES ('a')" );
		$this->assertQuery( "INSERT INTO high (name) VALUES ('a'), ('b'), ('c'), ('d'), ('e')" );

		// > 3
		$result = $this->assertQuery(
			'SELECT TABLE_NAME FROM information_schema.tables WHERE `AUTO_INCREMENT` > 3'
		);
		$this->assertCount( 1, $result );
		$this->assertSame( 'high', $result[0]->TABLE_NAME );

		// IS NULL
		$result = $this->assertQuery(
			'SELECT TABLE_NAME FROM information_schema.tables WHERE `AUTO_INCREMENT` IS NULL'
		);
		$this->assertCount( 1, $result );
		$this->assertSame( 'plain', $result[0]->TABLE_NAME );
	}

	public function testShowTableStatusAutoIncrement(): void {
		// A non-AUTO_INCREMENT table reports NULL.
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT)' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 'plain'" );
		$this->assertSame( null, $result[0]->Auto_increment );

		// A fresh AUTO_INCREMENT table reports 1.
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '1', $result[0]->Auto_increment );

		// After inserts, the sequence advances.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a'), ('b'), ('c')" );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '4', $result[0]->Auto_increment );

		// DELETE preserves the counter.
		$this->assertQuery( 'DELETE FROM t' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '4', $result[0]->Auto_increment );

		// TRUNCATE resets the counter.
		$this->assertQuery( 'TRUNCATE TABLE t' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '1', $result[0]->Auto_increment );
	}

	public function testShowTableStatusFilterByAutoIncrement(): void {
		$this->assertQuery( 'CREATE TABLE low (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE high (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT)' );
		$this->assertQuery( "INSERT INTO low (name) VALUES ('a')" );
		$this->assertQuery( "INSERT INTO high (name) VALUES ('a'), ('b'), ('c'), ('d'), ('e')" );

		// > 3
		$result = $this->assertQuery( 'SHOW TABLE STATUS WHERE `Auto_increment` > 3' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'high', $result[0]->Name );

		// IS NULL
		$result = $this->assertQuery( 'SHOW TABLE STATUS WHERE `Auto_increment` IS NULL' );
		$this->assertCount( 1, $result );
		$this->assertSame( 'plain', $result[0]->Name );
	}

	public function testShowCreateTableAutoIncrement(): void {
		// No AUTO_INCREMENT=N on a non-AUTO_INCREMENT table.
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT)' );
		$result = $this->assertQuery( 'SHOW CREATE TABLE plain' );
		$this->assertStringNotContainsString( 'AUTO_INCREMENT=', $result[0]->{'Create Table'} );

		// No AUTO_INCREMENT=N on a fresh AUTO_INCREMENT table (sequence not advanced).
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringNotContainsString( 'AUTO_INCREMENT=', $result[0]->{'Create Table'} );

		// After inserts, the sequence advances.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a'), ('b'), ('c')" );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'AUTO_INCREMENT=4', $result[0]->{'Create Table'} );

		// DELETE preserves the counter.
		$this->assertQuery( 'DELETE FROM t' );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'AUTO_INCREMENT=4', $result[0]->{'Create Table'} );

		// TRUNCATE resets the counter.
		$this->assertQuery( 'TRUNCATE TABLE t' );
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringNotContainsString( 'AUTO_INCREMENT=', $result[0]->{'Create Table'} );
	}


	public function testShowCreateTablePrimaryKeyWithIndexPrefix(): void {
		$this->assertQuery(
			'CREATE TABLE t (session_id MEDIUMTEXT NOT NULL, value INT, PRIMARY KEY (session_id(100)))'
		);
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString(
			'PRIMARY KEY (`session_id`(100))',
			$result[0]->{'Create Table'}
		);

		// A composite primary key preserves the prefix only where it is defined.
		$this->assertQuery(
			'CREATE TABLE t2 (a VARCHAR(255) NOT NULL, b MEDIUMTEXT NOT NULL, PRIMARY KEY (a, b(50)))'
		);
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertStringContainsString(
			'PRIMARY KEY (`a`, `b`(50))',
			$result[0]->{'Create Table'}
		);

		// Descending key parts are preserved as well, as in MySQL 8.
		$this->assertQuery(
			'CREATE TABLE t3 (a INT NOT NULL, b VARCHAR(10) NOT NULL, PRIMARY KEY (a DESC, b))'
		);
		$result = $this->assertQuery( 'SHOW CREATE TABLE t3' );
		$this->assertStringContainsString(
			'PRIMARY KEY (`a` DESC, `b`)',
			$result[0]->{'Create Table'}
		);
	}

	public function testCreateTableSetAutoIncrement(): void {
		$this->assertQuery(
			'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT=100'
		);
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '100', $result[0]->Auto_increment );

		// INSERT advances the sequence.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a')" );
		$this->assertSame( '100', $this->assertQuery( 'SELECT id FROM t' )[0]->id );

		// SHOW TABLE STATUS
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '101', $result[0]->Auto_increment );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'AUTO_INCREMENT=101', $result[0]->{'Create Table'} );

		// Without an AUTO_INCREMENT column, the option is ignored.
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT) AUTO_INCREMENT=500' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 'plain'" );
		$this->assertSame( null, $result[0]->Auto_increment );
	}

	public function testAlterTableSetAutoIncrement(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );

		// Set the sequence value on an empty table.
		$this->assertQuery( 'ALTER TABLE t AUTO_INCREMENT = 50' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '50', $result[0]->Auto_increment );

		// INSERT advances the sequence.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a')" );
		$this->assertSame( '50', $this->assertQuery( 'SELECT id FROM t' )[0]->id );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '51', $result[0]->Auto_increment );

		// Update the sequence value.
		$this->assertQuery( 'ALTER TABLE t AUTO_INCREMENT = 200' );

		// SHOW TABLE STATUS
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '200', $result[0]->Auto_increment );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertStringContainsString( 'AUTO_INCREMENT=200', $result[0]->{'Create Table'} );

		// Lowering the counter at or below MAX(id) clamps to MAX(id) + 1.
		$this->assertQuery( 'ALTER TABLE t AUTO_INCREMENT = 1' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '51', $result[0]->Auto_increment );

		// Without an AUTO_INCREMENT column, the option is ignored.
		$this->assertQuery( 'CREATE TABLE plain (id INT, name TEXT) AUTO_INCREMENT=500' );
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 'plain'" );
		$this->assertSame( null, $result[0]->Auto_increment );
	}

	/**
	 * @dataProvider tableRebuildsWithAutoIncrement
	 */
	public function testTableRebuildPreservesAutoIncrement( string $temporary, string $rebuild, array $setup, string $expected_id ): void {
		$this->assertQuery( "CREATE $temporary TABLE t (id BIGINT AUTO_INCREMENT PRIMARY KEY, name TEXT)" );
		foreach ( $setup as $query ) {
			$this->assertQuery( $query );
		}
		$rows = $this->assertQuery( 'SELECT * FROM t ORDER BY id' );

		$result = $this->assertQuery( $rebuild );
		if ( is_array( $result ) ) {
			$this->assertSame( 'OK', $result[0]->Msg_text );
		}
		$this->assertEquals( $rows, $this->assertQuery( 'SELECT id, name FROM t ORDER BY id' ) );
		if ( '' === $temporary ) {
			$this->assertSame( $expected_id, $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" )[0]->Auto_increment );
			$this->assertSame(
				$expected_id,
				$this->assertQuery( "SELECT `AUTO_INCREMENT` FROM information_schema.tables WHERE table_name = 't'" )[0]->AUTO_INCREMENT
			);
		}

		$this->assertQuery( "INSERT INTO t (name) VALUES ('next')" );
		$this->assertSame( $expected_id, $this->assertQuery( "SELECT id FROM t WHERE name = 'next'" )[0]->id );
	}

	public static function tableRebuildsWithAutoIncrement(): array {
		$states = array(
			'deleted highest ID' => array(
				array( "INSERT INTO t (name) VALUES ('a'), ('b'), ('c')", 'DELETE FROM t WHERE id = 3' ),
				'4',
			),
			'deleted all rows'   => array(
				array( "INSERT INTO t (name) VALUES ('a'), ('b'), ('c')", 'DELETE FROM t' ),
				'4',
			),
			'empty with seed'    => array( array( 'ALTER TABLE t AUTO_INCREMENT = 1000' ), '1000' ),
			'empty without seed' => array( array(), '1' ),
			'large sequence'     => array(
				array( "INSERT INTO t (id, name) VALUES (9007199254740993, 'a')", 'DELETE FROM t' ),
				'9007199254740994',
			),
			'updated highest ID' => array(
				array( "INSERT INTO t (name) VALUES ('a')", 'UPDATE t SET id = 100' ),
				'101',
			),
		);
		$cases  = array();
		foreach ( array( '', 'TEMPORARY' ) as $temporary ) {
			foreach ( array( 'ALTER TABLE t ADD COLUMN note TEXT', 'ALTER TABLE t MODIFY COLUMN name VARCHAR(100)', 'OPTIMIZE TABLE t', 'REPAIR TABLE t' ) as $rebuild ) {
				foreach ( $states as $state => list( $setup, $expected_id ) ) {
					$cases[ "$temporary $rebuild: $state" ] = array( $temporary, $rebuild, $setup, $expected_id );
				}
			}
		}
		return $cases;
	}

	public function testTableRebuildPreservesCreateTableAutoIncrementOption(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 1000' );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN note TEXT' );
		$this->assertQuery( 'OPTIMIZE TABLE t' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('next')" );
		$this->assertSame( '1000', $this->assertQuery( 'SELECT id FROM t' )[0]->id );
	}

	public function testTableRebuildAppliesExplicitAutoIncrementOption(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 1000' );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN a INT, AUTO_INCREMENT = 500' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a')" );
		$this->assertSame( '500', $this->assertQuery( "SELECT id FROM t WHERE name = 'a'" )[0]->id );

		$this->assertQuery( 'ALTER TABLE t ADD COLUMN b INT, AUTO_INCREMENT = 1' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('b')" );
		$this->assertSame( '501', $this->assertQuery( "SELECT id FROM t WHERE name = 'b'" )[0]->id );

		$this->assertQuery( 'ALTER TABLE t ADD COLUMN c INT, AUTO_INCREMENT = 2000' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('c')" );
		$this->assertSame( '2000', $this->assertQuery( "SELECT id FROM t WHERE name = 'c'" )[0]->id );
	}

	public function testTableRebuildPreservesAutoIncrementWithQuotedNames(): void {
		$this->assertQuery( "CREATE TABLE `a``b'c` (`i``d` INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 1000" );
		$this->assertQuery( "ALTER TABLE `a``b'c` CHANGE COLUMN `i``d` `new``id` BIGINT AUTO_INCREMENT" );
		$this->assertQuery( "INSERT INTO `a``b'c` (name) VALUES ('next')" );
		$this->assertSame( '1000', $this->assertQuery( "SELECT `new``id` AS id FROM `a``b'c`" )[0]->id );
	}

	public function testTableRebuildPreservesAutoIncrementWithDifferentTableNameCase(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 1000' );
		$this->assertQuery( 'ALTER TABLE T ADD COLUMN note TEXT' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('next')" );
		$this->assertSame( '1000', $this->assertQuery( 'SELECT id FROM t' )[0]->id );
	}

	public function testTableRebuildKeepsTemporaryAndPersistentSequencesSeparate(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 1000' );
		$this->assertQuery( 'CREATE TEMPORARY TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT = 500' );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN note TEXT' );
		$this->assertQuery( 'OPTIMIZE TABLE t' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('temporary')" );
		$this->assertSame( '500', $this->assertQuery( 'SELECT id FROM t' )[0]->id );

		$this->assertQuery( 'DROP TEMPORARY TABLE t' );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN note TEXT' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('persistent')" );
		$this->assertSame( '1000', $this->assertQuery( 'SELECT id FROM t' )[0]->id );
	}

	public function testTableRebuildWithoutAutoIncrement(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( "INSERT INTO t VALUES (1, 'a')" );
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN note TEXT' );
		$this->assertQuery( 'OPTIMIZE TABLE t' );
		$this->assertSame( 'a', $this->assertQuery( 'SELECT name FROM t' )[0]->name );
		$this->assertFalse( $this->sqlite->query( "SELECT 1 FROM sqlite_master WHERE name = 'sqlite_sequence'" )->fetchColumn() );

		$this->assertQuery( 'ALTER TABLE t MODIFY COLUMN id INT AUTO_INCREMENT' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('b')" );
		$this->assertSame( '2', $this->assertQuery( "SELECT id FROM t WHERE name = 'b'" )[0]->id );

		$this->assertQuery( 'ALTER TABLE t AUTO_INCREMENT = 1000' );
		$this->assertQuery( 'ALTER TABLE t MODIFY COLUMN id INT NOT NULL' );
		$this->assertFalse( $this->sqlite->query( "SELECT seq FROM sqlite_sequence WHERE name = 't'" )->fetchColumn() );
		$this->assertSame( null, $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" )[0]->Auto_increment );
	}

	public function testFailedTableRebuildPreservesAutoIncrement(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a'), ('a'), ('b')" );
		$this->assertQuery( 'DELETE FROM t WHERE id = 3' );
		try {
			$this->assertQuery( 'ALTER TABLE t ADD UNIQUE KEY unique_name (name)' );
			$this->fail( 'Adding a unique key on duplicate values must fail.' );
		} catch ( WP_MySQL_On_SQLite_Exception $e ) {
			$this->assertSame( '23000', $e->getCode() );
		}
		$this->assertQuery( "INSERT INTO t (name) VALUES ('next')" );
		$this->assertSame( '4', $this->assertQuery( "SELECT id FROM t WHERE name = 'next'" )[0]->id );
		$this->assertSame( array( 't' ), $this->sqlite->query( 'SELECT name FROM sqlite_sequence' )->fetchAll( PDO::FETCH_COLUMN ) );
	}

	public function testTemporaryTableAutoIncrement(): void {
		// Persistent and temporary tables must keep independent sequences.

		// Persistent table (next sequence value is 3).
		$this->assertQuery( 'CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT)' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('a'), ('b')" );

		// Temporary table with the same name (seeded to start at 500).
		$this->assertQuery(
			'CREATE TEMPORARY TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT) AUTO_INCREMENT=500'
		);

		// SHOW TABLE STATUS lists only persistent tables.
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertCount( 1, $result );
		$this->assertSame( '3', $result[0]->Auto_increment );

		// INFORMATION_SCHEMA.TABLES lists only persistent tables.
		$result = $this->assertQuery(
			"SELECT `AUTO_INCREMENT` FROM information_schema.tables WHERE table_name = 't'"
		);
		$this->assertCount( 1, $result );
		$this->assertSame( '3', $result[0]->AUTO_INCREMENT );

		// Unqualified statements target the temporary table.
		$this->assertQuery( "INSERT INTO t (name) VALUES ('x')" );
		$result = $this->assertQuery( "SELECT id FROM t WHERE name = 'x'" );
		$this->assertSame( '500', $result[0]->id );

		$this->assertQuery( 'ALTER TABLE t AUTO_INCREMENT = 1000' );
		$this->assertQuery( "INSERT INTO t (name) VALUES ('y')" );
		$this->assertSame( '1000', $this->assertQuery( "SELECT id FROM t WHERE name = 'y'" )[0]->id );

		// The persistent table's sequence remains unaffected.
		$result = $this->assertQuery( "SHOW TABLE STATUS LIKE 't'" );
		$this->assertSame( '3', $result[0]->Auto_increment );
	}

	public function testShowFullColumns(): void {
		$this->assertQuery( "CREATE TABLE t (id INT COMMENT 'Comment ID', name TEXT COMMENT 'Comment Name')" );
		$result = $this->assertQuery( 'SHOW FULL COLUMNS FROM t' );
		$this->assertEquals(
			array(
				(object) array(
					'Field'      => 'id',
					'Type'       => 'int',
					'Collation'  => null,
					'Null'       => 'YES',
					'Key'        => '',
					'Default'    => null,
					'Extra'      => '',
					'Privileges' => 'select,insert,update,references',
					'Comment'    => 'Comment ID',
				),
				(object) array(
					'Field'      => 'name',
					'Type'       => 'text',
					'Collation'  => 'utf8mb4_0900_ai_ci',
					'Null'       => 'YES',
					'Key'        => '',
					'Default'    => null,
					'Extra'      => '',
					'Privileges' => 'select,insert,update,references',
					'Comment'    => 'Comment Name',
				),
			),
			$result
		);
	}

	public function testShowColumnsLike(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, val1 INT, val2 INT, name TEXT)' );
		$result = $this->assertQuery( "SHOW COLUMNS FROM t LIKE 'val%'" );
		$this->assertEquals(
			array(
				(object) array(
					'Field'   => 'val1',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
				(object) array(
					'Field'   => 'val2',
					'Type'    => 'int',
					'Null'    => 'YES',
					'Key'     => '',
					'Default' => null,
					'Extra'   => '',
				),
			),
			$result
		);
	}

	public function testShowColumnsImplicitPrimaryKeyFromUniqueNotNullIndex(): void {
		$get_column_keys = function ( string $table_name ): array {
			$columns = $this->assertQuery(
				"SELECT column_name, column_key FROM information_schema.columns WHERE table_name = '$table_name' ORDER BY ordinal_position"
			);
			$keys    = array();
			foreach ( $columns as $column ) {
				$keys[ $column->COLUMN_NAME ] = $column->COLUMN_KEY;
			}
			return $keys;
		};

		// A UNIQUE NOT NULL index acts as the primary key when there is no PRIMARY KEY.
		$this->assertQuery( 'CREATE TABLE t1 (code VARCHAR(20) NOT NULL, label VARCHAR(20), UNIQUE KEY code (code))' );
		$this->assertSame(
			array(
				'code'  => 'PRI',
				'label' => '',
			),
			$get_column_keys( 't1' )
		);
		$this->assertSame(
			array(
				'code'  => 'PRI',
				'label' => '',
			),
			array_column( $this->assertQuery( 'SHOW COLUMNS FROM t1' ), 'Key', 'Field' )
		);

		// An inline UNIQUE NOT NULL column also becomes the primary key.
		$this->assertQuery( 'CREATE TABLE t2 (code INT NOT NULL UNIQUE, label INT)' );
		$this->assertSame(
			array(
				'code'  => 'PRI',
				'label' => '',
			),
			$get_column_keys( 't2' )
		);

		// All columns of a composite UNIQUE NOT NULL index become PRI.
		$this->assertQuery( 'CREATE TABLE t3 (a INT NOT NULL, b INT NOT NULL, c INT, UNIQUE KEY u (a, b))' );
		$this->assertSame(
			array(
				'a' => 'PRI',
				'b' => 'PRI',
				'c' => '',
			),
			$get_column_keys( 't3' )
		);

		// The first UNIQUE NOT NULL index in definition order wins.
		$this->assertQuery( 'CREATE TABLE t4 (a INT NOT NULL, b INT NOT NULL, UNIQUE KEY zz (a), UNIQUE KEY aa (b))' );
		$this->assertSame(
			array(
				'a' => 'PRI',
				'b' => 'UNI',
			),
			$get_column_keys( 't4' )
		);

		// A nullable UNIQUE index is not eligible, but a later NOT NULL one is.
		$this->assertQuery( 'CREATE TABLE t5 (a INT UNIQUE, b INT NOT NULL UNIQUE)' );
		$this->assertSame(
			array(
				'a' => 'UNI',
				'b' => 'PRI',
			),
			$get_column_keys( 't5' )
		);

		// An explicit PRIMARY KEY takes precedence and other unique indexes stay UNI.
		$this->assertQuery( 'CREATE TABLE t6 (id INT PRIMARY KEY, code INT NOT NULL UNIQUE)' );
		$this->assertSame(
			array(
				'id'   => 'PRI',
				'code' => 'UNI',
			),
			$get_column_keys( 't6' )
		);

		// Modifying a UNIQUE column to NULL makes it ineligible even when STATISTICS.NULLABLE is stale.
		$this->assertQuery( 'CREATE TABLE t7 (a INT NOT NULL UNIQUE, b INT)' );
		$this->assertQuery( 'ALTER TABLE t7 MODIFY a INT NULL' );
		$this->assertQuery( 'INSERT INTO t7 VALUES (NULL, 1)' );
		$this->assertQuery( 'ALTER TABLE t7 ADD KEY k (b)' );
		$this->assertSame(
			array(
				'a' => 'UNI',
				'b' => 'MUL',
			),
			$get_column_keys( 't7' )
		);
		$nullable = $this->assertQuery(
			"SELECT is_nullable FROM information_schema.columns WHERE table_name = 't7' AND column_name = 'a'"
		);
		$this->assertSame( 'YES', $nullable[0]->IS_NULLABLE );

		// A SERIAL column implies a UNIQUE NOT NULL index and keeps PRI ahead of later unique indexes.
		$this->assertQuery( 'CREATE TABLE t8 (id SERIAL, code INT NOT NULL UNIQUE)' );
		$this->assertSame(
			array(
				'id'   => 'PRI',
				'code' => 'UNI',
			),
			$get_column_keys( 't8' )
		);

		// Mixed table-level and inline indexes preserve CREATE TABLE definition order.
		$this->assertQuery( 'CREATE TABLE t9 (a INT NOT NULL, UNIQUE KEY first_key (a), b INT NOT NULL UNIQUE)' );
		$this->assertSame(
			array(
				'a' => 'PRI',
				'b' => 'UNI',
			),
			$get_column_keys( 't9' )
		);

		// A table-level index may reference a column defined later in CREATE TABLE.
		$this->assertQuery( 'CREATE TABLE t10 (a INT, UNIQUE KEY u (b), b INT NOT NULL)' );
		$this->assertSame(
			array(
				'a' => '',
				'b' => 'PRI',
			),
			$get_column_keys( 't10' )
		);
	}

	private function assertTableEmpty( $table_name, $empty_var ) {

		$this->assertQuery(
			"SELECT COUNT(*) num FROM $table_name"
		);

		$actual = $this->last_result;
		if ( $empty_var ) {
			$this->assertEquals( 0, $actual[0]->num, "$table_name is not empty" );
		} else {
			$this->assertGreaterThan( 0, $actual[0]->num, "$table_name is empty" );
		}
	}

	public function testTruncateTable() {
		$this->assertQuery(
			'CREATE TABLE wp_comments ( comment_author TEXT, comment_content TEXT )'
		);

		$this->assertQuery(
			"INSERT INTO wp_comments ( comment_author, comment_content ) VALUES ( 'PhpUnit', 'Testing' )"
		);

		$this->assertQuery(
			"INSERT INTO wp_comments ( comment_author, comment_content ) VALUES  ( 'PhpUnit0', 'Testing0' ), ( 'PhpUnit1', 'Testing1' ), ( 'PhpUnit2', 'Testing2' )"
		);

		$this->assertTableEmpty( 'wp_comments', false );

		$this->assertQuery(
			'TRUNCATE TABLE wp_comments;'
		);
		$actual = $this->last_result;
		$this->assertSame( 0, $actual );
		$this->assertTableEmpty( 'wp_comments', true );
	}

	public function testBogusQuery() {
		$this->expectExceptionMessage(
			"SQLSTATE[42S02]: Base table or view not found: 1146 Table 'bogus' doesn't exist"
		);
		$this->assertQuery(
			'SELECT 1, BOGUS(1) FROM bogus;'
		);
	}

	public function testInformationSchemaTableConstraintsCreateTable(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				a INT PRIMARY KEY,
				b INT UNIQUE,
				c INT,
				d INT,
				CONSTRAINT unique_b_c UNIQUE (b, c),
				INDEX inex_c_d (c, d)
			)'
		);

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'unique_b_c',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);
	}

	public function testInformationSchemaTableConstraintsDropTable(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT PRIMARY KEY, b INT UNIQUE)' );
		$this->assertQuery( 'DROP TABLE t' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $result );
	}

	public function testInformationSchemaTableConstraintsAddColumn(): void {
		$this->assertQuery(
			'CREATE TABLE t ( a INT )'
		);

		// Add a column with a primary key constraint.
		$this->assertQuery( 'ALTER TABLE t ADD COLUMN b INT PRIMARY KEY' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		$this->assertQuery( 'ALTER TABLE t ADD COLUMN c INT UNIQUE' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);
	}

	public function testInformationSchemaTableConstraintsChangeColumn(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT, b INT)' );

		// Add a primary key constraint.
		$this->assertQuery( 'ALTER TABLE t CHANGE COLUMN a a INT PRIMARY KEY' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Add a unique constraint.
		$this->assertQuery( 'ALTER TABLE t MODIFY COLUMN b INT UNIQUE' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);
	}

	public function testInformationSchemaTableConstraintsDropColumn(): void {
		$this->assertQuery(
			'CREATE TABLE t (
				id INT,
				a INT,
				b INT,
				c INT,
				CONSTRAINT c_primary PRIMARY KEY (a, b),
				CONSTRAINT c_unique UNIQUE (b, c),
				INDEX id (a, b, c)
			)'
		);

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c_unique',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Drop column "b" - all constraints will remain.
		$this->assertQuery( 'ALTER TABLE t DROP COLUMN b' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c_unique',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Drop column "c" - the unique constraint will be removed.
		$this->assertQuery( 'ALTER TABLE t DROP COLUMN c' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Drop column "a" - the primary key will be removed.
		$this->assertQuery( 'ALTER TABLE t DROP COLUMN a' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $result );
	}

	public function testInformationSchemaTableConstraintsAddConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT, b INT)' );

		// Add a primary key constraint.
		$this->assertQuery( 'ALTER TABLE t ADD CONSTRAINT primary_key_a PRIMARY KEY (a)' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Add a unique constraint.
		$this->assertQuery( 'ALTER TABLE t ADD CONSTRAINT unique_b UNIQUE (b)' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'unique_b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Add a unique constraint with a composite key.
		$this->assertQuery( 'ALTER TABLE t ADD CONSTRAINT unique_a_b UNIQUE (a, b)' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'PRIMARY',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'PRIMARY KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'unique_b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'unique_a_b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);
	}

	public function testInformationSchemaTableConstraintsDropIndex(): void {
		$this->assertQuery( 'CREATE TABLE t (a INT PRIMARY KEY, b INT UNIQUE)' );

		// Drop the primary key index.
		$this->assertQuery( 'ALTER TABLE t DROP INDEX `PRIMARY`' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'b',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'UNIQUE',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// Drop the unique index.
		$this->assertQuery( 'ALTER TABLE t DROP INDEX b' );
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertEquals( array(), $result );
	}

	public function testInformationSchemaForeignKeys(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				FOREIGN KEY (id) REFERENCES t1 (id),
				FOREIGN KEY idx_name (id) REFERENCES t1 (id),
				CONSTRAINT fk1 FOREIGN KEY (id) REFERENCES t1 (id),
				CONSTRAINT fk2 FOREIGN KEY idx_name (id) REFERENCES t1 (id),
				CONSTRAINT fk3 FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE CASCADE,
				CONSTRAINT fk4 FOREIGN KEY (id) REFERENCES t1 (id) ON UPDATE CASCADE,
				CONSTRAINT fk5 FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE CASCADE ON UPDATE CASCADE
			)'
		);

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't2_ibfk_1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't2_ibfk_2',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk2',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk3',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk4',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk5',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 't2_ibfk_1',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 't2_ibfk_2',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk1',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk2',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk3',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'CASCADE',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk4',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'CASCADE',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk5',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'CASCADE',
					'DELETE_RULE'               => 'CASCADE',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.KEY_COLUMN_USAGE
		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 't2_ibfk_1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 't2_ibfk_2',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk2',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk3',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk4',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk5',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
			),
			$result
		);

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  CONSTRAINT `fk1` FOREIGN KEY (`id`) REFERENCES `t1` (`id`),',
							'  CONSTRAINT `fk2` FOREIGN KEY (`id`) REFERENCES `t1` (`id`),',
							'  CONSTRAINT `fk3` FOREIGN KEY (`id`) REFERENCES `t1` (`id`) ON DELETE CASCADE,',
							'  CONSTRAINT `fk4` FOREIGN KEY (`id`) REFERENCES `t1` (`id`) ON UPDATE CASCADE,',
							'  CONSTRAINT `fk5` FOREIGN KEY (`id`) REFERENCES `t1` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,',
							'  CONSTRAINT `t2_ibfk_1` FOREIGN KEY (`id`) REFERENCES `t1` (`id`),',
							'  CONSTRAINT `t2_ibfk_2` FOREIGN KEY (`id`) REFERENCES `t1` (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaInlineForeignKeys(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name VARCHAR(255))' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				t1_id INT REFERENCES t1 (id),
				t1_name VARCHAR(255) REFERENCES t1 (name) ON DELETE CASCADE
			)'
		);

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertEquals( array(), $result );

		// INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertEquals( array(), $result );

		// INFORMATION_SCHEMA.KEY_COLUMN_USAGE
		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertEquals( array(), $result );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `t1_id` int DEFAULT NULL,',
							'  `t1_name` varchar(255) DEFAULT NULL',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaForeignKeysWithMultipleColumns(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT, name VARCHAR(255))' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				name VARCHAR(255),
				FOREIGN KEY (id, name) REFERENCES t1 (id, name)
			)'
		);

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't2_ibfk_1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 't2_ibfk_1',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => null,
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.KEY_COLUMN_USAGE
		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 't2_ibfk_1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 't2_ibfk_1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'name',
					'ORDINAL_POSITION'              => '2',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '2',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'name',
				),
			),
			$result
		);

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `name` varchar(255) DEFAULT NULL,',
							'  CONSTRAINT `t2_ibfk_1` FOREIGN KEY (`id`, `name`) REFERENCES `t1` (`id`, `name`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaForeignKeysReferencingShorterUniqueKey(): void {
		// The referenced table also has a unique key with fewer columns than the reference.
		$this->assertQuery(
			'CREATE TABLE t1 (
				id INT,
				name VARCHAR(255),
				UNIQUE KEY u_id (id),
				UNIQUE KEY u_id_name (id, name)
			)'
		);
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				name VARCHAR(255),
				FOREIGN KEY (id, name) REFERENCES t1 (id, name)
			)'
		);

		$result = $this->assertQuery( "SELECT unique_constraint_name FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'UNIQUE_CONSTRAINT_NAME' => 'u_id_name',
				),
			),
			$result
		);
	}

	public function testInformationSchemaForeignKeysReferencingColumnsInDifferentLetterCase(): void {
		$this->assertQuery(
			'CREATE TABLE t1 (
				id INT PRIMARY KEY,
				code INT,
				a INT NOT NULL,
				b INT NOT NULL,
				UNIQUE KEY u_code (code),
				UNIQUE KEY u_a_b (a, b)
			)'
		);
		$this->assertQuery(
			'CREATE TABLE t2 (
				t1_id INT,
				x INT,
				y INT,
				FOREIGN KEY (t1_id) REFERENCES t1 (ID),
				FOREIGN KEY (x, y) REFERENCES t1 (A, b)
			)'
		);
		$this->assertQuery( 'ALTER TABLE t2 ADD COLUMN z INT, ADD CONSTRAINT fk_z FOREIGN KEY (z) REFERENCES t1 (CoDe)' );

		$result = $this->assertQuery(
			"SELECT constraint_name, unique_constraint_name
			FROM information_schema.referential_constraints
			WHERE table_name = 't2'
			ORDER BY constraint_name"
		);
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_NAME'        => 'fk_z',
					'UNIQUE_CONSTRAINT_NAME' => 'u_code',
				),
				(object) array(
					'CONSTRAINT_NAME'        => 't2_ibfk_1',
					'UNIQUE_CONSTRAINT_NAME' => 'PRIMARY',
				),
				(object) array(
					'CONSTRAINT_NAME'        => 't2_ibfk_2',
					'UNIQUE_CONSTRAINT_NAME' => 'u_a_b',
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableAddForeignKeys(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name VARCHAR(255))' );
		$this->assertQuery( 'CREATE TABLE t2 (id INT)' );
		$this->assertQuery( 'ALTER TABLE t2 ADD FOREIGN KEY (id) REFERENCES t1 (id)' );
		$this->assertQuery( 'ALTER TABLE t2 ADD CONSTRAINT fk1 FOREIGN KEY (id) REFERENCES t1 (id) ON DELETE CASCADE' );

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't2_ibfk_1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'fk1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't2',
					'CONSTRAINT_TYPE'    => 'FOREIGN KEY',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 't2_ibfk_1',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'NO ACTION',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
				(object) array(
					'CONSTRAINT_CATALOG'        => 'def',
					'CONSTRAINT_SCHEMA'         => 'wp',
					'CONSTRAINT_NAME'           => 'fk1',
					'UNIQUE_CONSTRAINT_CATALOG' => 'def',
					'UNIQUE_CONSTRAINT_SCHEMA'  => 'wp',
					'UNIQUE_CONSTRAINT_NAME'    => 'PRIMARY',
					'MATCH_OPTION'              => 'NONE',
					'UPDATE_RULE'               => 'NO ACTION',
					'DELETE_RULE'               => 'CASCADE',
					'TABLE_NAME'                => 't2',
					'REFERENCED_TABLE_NAME'     => 't1',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.KEY_COLUMN_USAGE
		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 't2_ibfk_1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
				(object) array(
					'CONSTRAINT_CATALOG'            => 'def',
					'CONSTRAINT_SCHEMA'             => 'wp',
					'CONSTRAINT_NAME'               => 'fk1',
					'TABLE_CATALOG'                 => 'def',
					'TABLE_SCHEMA'                  => 'wp',
					'TABLE_NAME'                    => 't2',
					'COLUMN_NAME'                   => 'id',
					'ORDINAL_POSITION'              => '1',
					'POSITION_IN_UNIQUE_CONSTRAINT' => '1',
					'REFERENCED_TABLE_SCHEMA'       => 'wp',
					'REFERENCED_TABLE_NAME'         => 't1',
					'REFERENCED_COLUMN_NAME'        => 'id',
				),
			),
			$result
		);

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  CONSTRAINT `fk1` FOREIGN KEY (`id`) REFERENCES `t1` (`id`) ON DELETE CASCADE,',
							'  CONSTRAINT `t2_ibfk_1` FOREIGN KEY (`id`) REFERENCES `t1` (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableDropForeignKeys(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name VARCHAR(255))' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				t1_id INT,
				FOREIGN KEY (t1_id) REFERENCES t1 (id),
				FOREIGN KEY (t1_id) REFERENCES t1 (id),
				CONSTRAINT fk1 FOREIGN KEY (t1_id) REFERENCES t1 (id) ON DELETE CASCADE
			)'
		);

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertCount( 3, $result );

		// INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertCount( 3, $result );

		// INFORMATION_SCHEMA.KEY_COLUMN_USAGE
		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertCount( 3, $result );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `t1_id` int DEFAULT NULL,',
							'  CONSTRAINT `fk1` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`) ON DELETE CASCADE,',
							'  CONSTRAINT `t2_ibfk_1` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`),',
							'  CONSTRAINT `t2_ibfk_2` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);

		// DROP the first foreign key.
		$this->assertQuery( 'ALTER TABLE t2 DROP FOREIGN KEY t2_ibfk_1' );

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertCount( 2, $result );
		$this->assertEquals( 't2_ibfk_2', $result[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'fk1', $result[1]->CONSTRAINT_NAME );

		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertCount( 2, $result );
		$this->assertEquals( 't2_ibfk_2', $result[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'fk1', $result[1]->CONSTRAINT_NAME );

		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertCount( 2, $result );
		$this->assertEquals( 't2_ibfk_2', $result[0]->CONSTRAINT_NAME );
		$this->assertEquals( 'fk1', $result[1]->CONSTRAINT_NAME );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `t1_id` int DEFAULT NULL,',
							'  CONSTRAINT `fk1` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`) ON DELETE CASCADE,',
							'  CONSTRAINT `t2_ibfk_2` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);

		// DROP the second foreign key.
		$this->assertQuery( 'ALTER TABLE t2 DROP FOREIGN KEY t2_ibfk_2' );

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'fk1', $result[0]->CONSTRAINT_NAME );

		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'fk1', $result[0]->CONSTRAINT_NAME );

		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertCount( 1, $result );
		$this->assertEquals( 'fk1', $result[0]->CONSTRAINT_NAME );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `t1_id` int DEFAULT NULL,',
							'  CONSTRAINT `fk1` FOREIGN KEY (`t1_id`) REFERENCES `t1` (`id`) ON DELETE CASCADE',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);

		// DROP the third foreign key.
		$this->assertQuery( 'ALTER TABLE t2 DROP FOREIGN KEY fk1' );

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$this->assertCount( 0, $result );

		$result = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$this->assertCount( 0, $result );

		$result = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$this->assertCount( 0, $result );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t2' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't2',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t2` (',
							'  `id` int DEFAULT NULL,',
							'  `t1_id` int DEFAULT NULL',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableDropPrimaryKey(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(255))' );

		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t` (',
							'  `id` int NOT NULL,',
							'  `name` varchar(255) DEFAULT NULL,',
							'  PRIMARY KEY (`id`)',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);

		$this->assertQuery( 'ALTER TABLE t DROP PRIMARY KEY' );

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertCount( 0, $result );

		// INFORMATION_SCHEMA.STATISTICS
		$result = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't'" );
		$this->assertCount( 0, $result );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t` (',
							'  `id` int NOT NULL,',
							'  `name` varchar(255) DEFAULT NULL',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableDropUniqueKey(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, name TEXT, CONSTRAINT c UNIQUE (name))' );
		$this->assertQuery( 'ALTER TABLE t DROP INDEX c' );

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );

		// INFORMATION_SCHEMA.STATISTICS
		$result = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't'" );
		$this->assertCount( 0, $result );

		// SHOW CREATE TABLE
		$result = $this->assertQuery( 'SHOW CREATE TABLE t' );
		$this->assertEquals(
			array(
				(object) array(
					'Table'        => 't',
					'Create Table' => implode(
						"\n",
						array(
							'CREATE TABLE `t` (',
							'  `id` int DEFAULT NULL,',
							'  `name` text DEFAULT NULL',
							') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci',
						)
					),
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableDropConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name VARCHAR(255))' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT PRIMARY KEY,
				name VARCHAR(255),
				CONSTRAINT fk FOREIGN KEY (id) REFERENCES t1 (id),
				CONSTRAINT name_unique UNIQUE (name)
			)'
		);

		// Check the constraint records.
		$table_constraints       = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$key_column_usage        = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$statistics              = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't2'" );
		$this->assertCount( 3, $table_constraints );
		$this->assertCount( 1, $referential_constraints );
		$this->assertCount( 3, $key_column_usage );
		$this->assertCount( 2, $statistics );

		// Drop the primary key constraint.
		$this->assertQuery( 'ALTER TABLE t2 DROP PRIMARY KEY' );
		$table_constraints       = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$key_column_usage        = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$statistics              = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't2'" );
		$this->assertCount( 2, $table_constraints );
		$this->assertCount( 1, $referential_constraints );
		$this->assertCount( 2, $key_column_usage );
		$this->assertCount( 1, $statistics );

		// Drop the unique key constraint.
		$this->assertQuery( 'ALTER TABLE t2 DROP CONSTRAINT name_unique' );
		$table_constraints       = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$key_column_usage        = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$statistics              = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't2'" );
		$this->assertCount( 1, $table_constraints );
		$this->assertCount( 1, $referential_constraints );
		$this->assertCount( 1, $key_column_usage );
		$this->assertCount( 0, $statistics );

		// Drop the foreign key constraint.
		$this->assertQuery( 'ALTER TABLE t2 DROP FOREIGN KEY fk' );
		$table_constraints       = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't2'" );
		$referential_constraints = $this->assertQuery( "SELECT * FROM information_schema.referential_constraints WHERE table_name = 't2'" );
		$key_column_usage        = $this->assertQuery( "SELECT * FROM information_schema.key_column_usage WHERE table_name = 't2'" );
		$statistics              = $this->assertQuery( "SELECT * FROM information_schema.statistics WHERE table_name = 't2'" );
		$this->assertCount( 0, $table_constraints );
		$this->assertCount( 0, $referential_constraints );
		$this->assertCount( 0, $key_column_usage );
		$this->assertCount( 0, $statistics );
	}

	public function testInformationSchemaAlterTableDropMissingConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY)' );

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "SQLSTATE[HY000]: General error: 3940 Constraint 'cnst' does not exist." );
		$this->expectExceptionCode( 'HY000' );
		$this->assertQuery( 'ALTER TABLE t1 DROP CONSTRAINT cnst' );
	}

	public function testInformationSchemaAlterTableDropConstraintWithAmbiguousName(): void {
		$this->assertQuery( 'CREATE TABLE t1 (id INT PRIMARY KEY, name VARCHAR(255))' );
		$this->assertQuery(
			'CREATE TABLE t2 (
				id INT,
				CONSTRAINT cnst UNIQUE (id),
				CONSTRAINT cnst FOREIGN KEY (id) REFERENCES t1 (id)
			)'
		);

		$this->expectException( WP_MySQL_On_SQLite_Exception::class );
		$this->expectExceptionMessage( "SQLSTATE[HY000]: General error: 3939 Table has multiple constraints with the name 'cnst'. Please use constraint specific 'DROP' clause." );
		$this->expectExceptionCode( 'HY000' );
		$this->assertQuery( 'ALTER TABLE t2 DROP CONSTRAINT cnst' );
	}

	public function testInformationSchemaCheckConstraints(): void {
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

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't' ORDER BY CONSTRAINT_NAME" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c2',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c3',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_2',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_3',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_4',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.CHECK_CONSTRAINTS
		$result = $this->assertQuery( 'SELECT * FROM information_schema.check_constraints ORDER BY CONSTRAINT_NAME' );
		$this->assertCount( 7, $result );

		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c1',
					'CHECK_CLAUSE'       => 'id < 10',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c2',
					'CHECK_CLAUSE'       => 'start_timestamp < end_timestamp',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c3',
					'CHECK_CLAUSE'       => 'length(data)< 20',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_1',
					'CHECK_CLAUSE'       => 'id > 0',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_2',
					'CHECK_CLAUSE'       => "name != ''",
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_3',
					'CHECK_CLAUSE'       => 'score > 0 AND score < 100',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_4',
					'CHECK_CLAUSE'       => 'json_valid(data)',
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableAddCheckConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT)' );

		// ADD CONSTRAINT syntax.
		$this->assertQuery( 'ALTER TABLE t ADD CONSTRAINT c CHECK (id > 0)' );

		// ADD CHECK syntax.
		$this->assertQuery( 'ALTER TABLE t ADD CHECK (id < 10)' );

		// INFORMATION_SCHEMA.TABLE_CONSTRAINTS
		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't' ORDER BY CONSTRAINT_NAME" );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_1',
					'TABLE_SCHEMA'       => 'wp',
					'TABLE_NAME'         => 't',
					'CONSTRAINT_TYPE'    => 'CHECK',
					'ENFORCED'           => 'YES',
				),
			),
			$result
		);

		// INFORMATION_SCHEMA.CHECK_CONSTRAINTS
		$result = $this->assertQuery( 'SELECT * FROM information_schema.check_constraints ORDER BY CONSTRAINT_NAME' );
		$this->assertEquals(
			array(
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 'c',
					'CHECK_CLAUSE'       => 'id > 0',
				),
				(object) array(
					'CONSTRAINT_CATALOG' => 'def',
					'CONSTRAINT_SCHEMA'  => 'wp',
					'CONSTRAINT_NAME'    => 't_chk_1',
					'CHECK_CLAUSE'       => 'id < 10',
				),
			),
			$result
		);
	}

	public function testInformationSchemaAlterTableDropCheckConstraint(): void {
		$this->assertQuery( 'CREATE TABLE t (id INT, CONSTRAINT c1 CHECK (id > 0), CONSTRAINT c2 CHECK (id < 10))' );

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertCount( 2, $result );

		$result = $this->assertQuery( 'SELECT * FROM information_schema.check_constraints' );
		$this->assertCount( 2, $result );

		// DROP CONSTRAINT syntax.
		$this->assertQuery( 'ALTER TABLE t DROP CONSTRAINT c1' );

		// DROP CHECK syntax.
		$this->assertQuery( 'ALTER TABLE t DROP CHECK c2' );

		$result = $this->assertQuery( "SELECT * FROM information_schema.table_constraints WHERE table_name = 't'" );
		$this->assertCount( 0, $result );

		$result = $this->assertQuery( 'SELECT * FROM information_schema.check_constraints' );
		$this->assertCount( 0, $result );
	}

	private function getSqliteSchema(): array {
		return $this->sqlite->query(
			"SELECT 'main' AS db, type, name, tbl_name, sql FROM sqlite_master
			UNION ALL
			SELECT 'temp' AS db, type, name, tbl_name, sql FROM sqlite_temp_master
			ORDER BY db, type, name"
		)->fetchAll( PDO::FETCH_ASSOC );
	}
}
