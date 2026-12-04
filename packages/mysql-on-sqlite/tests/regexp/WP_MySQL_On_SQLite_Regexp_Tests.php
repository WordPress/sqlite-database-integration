<?php

use PHPUnit\Framework\TestCase;

/**
 * Check the REGEXP functions against results recorded from MySQL.
 *
 * Each source in "data" has cases of a pattern, a subject, and a match type, with the
 * results that MySQL returned for each REGEXP function. Each check runs through the driver:
 *
 *   regexp_like       REGEXP_LIKE(subject, pattern[, match_type])
 *   regexp_instr      REGEXP_INSTR(subject, pattern, 1, 1, 0[, match_type])
 *   regexp_instr_end  REGEXP_INSTR(subject, pattern, 1, 1, 1[, match_type])
 *   regexp_substr     REGEXP_SUBSTR(subject, pattern, 1, 1[, match_type])
 *   regexp_replace    REGEXP_REPLACE(subject, pattern, template, 1, 0[, match_type])
 *
 * A case with a null match type runs without the argument, so the case sensitivity
 * comes from the collation, utf8mb4_0900_ai_ci, which ignores case. The template
 * wraps every match and its capture groups, like "<$0|$1|$2>".
 *
 * A check passes when the driver returns the same value as MySQL, or raises an error
 * with the same MySQL error code, without any PHP warning or notice. Track failures
 * per check so a wrong start position cannot hide a change to the end position.
 */
class WP_MySQL_On_SQLite_Regexp_Tests extends TestCase {
	const DATA_DIR = __DIR__ . '/data';
	const SOURCES  = array( 'mysql-server-suite', 'icu-regextst' );

	// The SQL of each check, with the subject, pattern, template, and match type argument.
	const QUERIES = array(
		'regexp_like'      => 'SELECT REGEXP_LIKE(%1$s, %2$s%4$s)',
		'regexp_instr'     => 'SELECT REGEXP_INSTR(%1$s, %2$s, 1, 1, 0%4$s)',
		'regexp_instr_end' => 'SELECT REGEXP_INSTR(%1$s, %2$s, 1, 1, 1%4$s)',
		'regexp_substr'    => 'SELECT REGEXP_SUBSTR(%1$s, %2$s, 1, 1%4$s)',
		'regexp_replace'   => 'SELECT REGEXP_REPLACE(%1$s, %2$s, %3$s, 1, 0%4$s)',
	);

	/**
	 * Check that exactly the known failures fail.
	 *
	 * @dataProvider data_checks
	 */
	public function test_mysql_results( string $source, string $check ): void {
		$failures = self::run_check( $source, $check );
		$known    = self::get_known_failures( $check )[ $source ];

		$new_failures = array_diff_key( $failures, array_flip( $known ) );
		$new_passes   = array_values( array_diff( $known, array_keys( $failures ) ) );

		$report = '';
		if ( $new_failures ) {
			$report .= sprintf( "%d cases fail, but they are not known failures:\n", count( $new_failures ) );
			foreach ( array_slice( $new_failures, 0, 20, true ) as $key => $failure ) {
				$report .= "  $source:$key  $failure\n";
			}
		}
		if ( $new_passes ) {
			$report .= sprintf( "%d known failures pass: %s\n", count( $new_passes ), implode( ' ', array_slice( $new_passes, 0, 20 ) ) );
		}
		if ( $report ) {
			$report .= sprintf( 'If this is expected, update %s::get_known_failures().', static::class );
		}
		$this->assertTrue( '' === $report, $report );
	}

	public static function data_checks(): array {
		$datasets = array();
		foreach ( self::SOURCES as $source ) {
			foreach ( array_keys( self::QUERIES ) as $check ) {
				$datasets[ "$source $check" ] = array( $source, $check );
			}
		}
		return $datasets;
	}

	/**
	 * Read the cases of a source.
	 *
	 * @return array[] The cases.
	 */
	public static function read_cases( string $source ): array {
		$data = json_decode( file_get_contents( self::DATA_DIR . "/$source.json" ), true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( "Invalid data for source '$source': " . json_last_error_msg() );
		}
		return $data['cases'];
	}

	/**
	 * Build the SQL of a check, from SQL expressions for its subject, pattern, and template.
	 *
	 * MySQL needs a literal match type, so the match type is checked and inlined.
	 */
	public static function build_query( string $check, string $subject, string $pattern, string $template, ?string $match_type ): string {
		if ( null !== $match_type && ! preg_match( '/^[cimnu]*$/D', $match_type ) ) {
			throw new InvalidArgumentException( "Invalid match type: $match_type" );
		}
		$match_type_argument = null === $match_type ? '' : ", '$match_type'";
		return sprintf( self::QUERIES[ $check ], $subject, $pattern, $template, $match_type_argument );
	}

	/**
	 * Get a replacement template that wraps every match and its capture groups.
	 *
	 * MySQL raises an error for a group past the last one, so it needs the group count.
	 */
	public static function get_template( int $groups ): string {
		$template = '<$0';
		for ( $group = 1; $group <= $groups; $group++ ) {
			$template .= '|$' . $group;
		}
		return $template . '>';
	}

	/**
	 * Get the known failures for a check on this version of PCRE.
	 *
	 * @param string $check The check to run.
	 * @return array[] The failing case IDs for each source.
	 */
	private static function get_known_failures( string $check ): array {
		$pcre_version = explode( ' ', PCRE_VERSION )[0];

		$uses_start = in_array( $check, array( 'regexp_instr', 'regexp_substr', 'regexp_replace' ), true );
		$uses_end   = in_array( $check, array( 'regexp_instr_end', 'regexp_substr', 'regexp_replace' ), true );

		// Case IDs that fail for every check on every version of PCRE.
		$mysql = array_merge(
			// Hyphens next to POSIX classes.
			range( 9591, 9616 ),
			range( 9649, 9662 ),
			range( 9665, 9668 ),
			// Named characters and long Unicode property names.
			range( 12325, 12376 ),
			range( 12455, 12510 ),
			// Empty patterns raise a different error number.
			range( 12589, 12612 )
		);
		$icu = array_merge(
			range( 133, 136 ),
			range( 146, 149 ),
			array( 165, 166 ),
			array( 209, 210 ),
			range( 219, 224 ),
			range( 227, 234 ),
			array( 329, 330 ),
			range( 365, 368 ),
			range( 373, 378 ),
			range( 383, 400 ),
			range( 520, 525 ),
			range( 538, 547 ),
			range( 564, 567 ),
			range( 580, 585 ),
			array( 590, 591 ),
			range( 626, 633 ),
			array( 705, 706 ),
			range( 709, 720 ),
			range( 725, 728 ),
			array( 843, 844 ),
			range( 931, 936 ),
			array( 941, 942 ),
			range( 949, 952 ),
			range( 963, 970 ),
			range( 975, 982 ),
			array( 985, 986 ),
			range( 993, 998 ),
			range( 1001, 1012 ),
			range( 1015, 1024 ),
			array( 1027, 1028 ),
			array( 1031, 1032 ),
			array( 1035, 1036 ),
			array( 1039, 1040 ),
			array( 1043, 1044 ),
			range( 1047, 1052 ),
			range( 1055, 1058 ),
			array( 1065, 1066 ),
			range( 1081, 1142 ),
			range( 1179, 1182 ),
			array( 1185, 1186 ),
			array( 1199, 1200 ),
			array( 1221, 1222 ),
			range( 1225, 1228 ),
			array( 1231, 1232 ),
			range( 1239, 1242 ),
			range( 1247, 1256 ),
			array( 1259, 1260 ),
			array( 1263, 1264 ),
			array( 1301, 1302 ),
			array( 1318, 1319 ),
			range( 1330, 1339 ),
			range( 1364, 1367 ),
			range( 1370, 1451 ),
			range( 1454, 1459 ),
			range( 1466, 1485 ),
			array( 1490, 1491 ),
			array( 1494, 1495 ),
			range( 1506, 1509 ),
			range( 2768, 2779 ),
			range( 3338, 3345 ),
			range( 3396, 3403 ),
			range( 3518, 3525 ),
			range( 3538, 3545 ),
			range( 3606, 3611 ),
			range( 3836, 3839 )
		);

		// A pattern can match in both engines but produce a different match or position.
		if ( 'regexp_like' !== $check ) {
			array_push( $icu, 953, 954, 999, 1000, 1013, 1014, 1025, 1026, 1041, 1042 );
		}
		if ( $uses_start ) {
			array_push( $icu, 1261, 1262 );
		}
		if ( $uses_end ) {
			array_push( $icu, 1243, 1244, 1267, 1268, 1269, 1270, 1271, 1272, 3508, 3509 );
		}
		if ( 'regexp_replace' === $check ) {
			array_push( $mysql, 1529, 1530, 1697, 1698, 8349, 8350, 12579, 12580 );
			array_push( $icu, 217, 218, 879, 880, 881, 882, 895, 896, 919, 1170, 1171, 1872, 1873 );
		}

		if ( version_compare( $pcre_version, '10', '>=' ) ) {
			// PCRE2 rejects a hyphen after a POSIX class and a set difference after a class.
			array_push( $mysql, ...range( 9617, 9648 ) );
			array_push( $mysql, 9663, 9664 );
			array_push( $icu, 1033, 1034 );
		} else {
			// PCRE 8 treats these hyphens literally. Only some checks differ from MySQL.
			if ( $uses_end ) {
				array_push( $mysql, 9643, 9644 );
			}
			if ( 'regexp_like' !== $check ) {
				array_push( $mysql, 9647, 9648 );
				$icu[] = 1034;
			}

			// PCRE 8 rejects these nested lookbehinds as variable-length.
			array_push( $icu, 45, 46, 1496, 1497 );

			// PCRE 8 splits some grapheme clusters that ICU and PCRE2 keep whole.
			if ( $uses_end ) {
				array_push( $mysql, 12583, 12584 );
			}
			if ( 'regexp_replace' === $check ) {
				array_push( $icu, 265, 266, 267, 268 );
			}
		}

		// Before PCRE2 10.35, a repeated group with a backreference to itself was atomic.
		if ( version_compare( $pcre_version, '10.35', '<' ) ) {
			array_push( $mysql, 6471, 6472 );
		}

		// Binary Unicode properties such as \p{Alphabetic} arrived in PCRE2 10.40.
		if ( version_compare( $pcre_version, '10.40', '<' ) ) {
			array_push( $mysql, ...range( 12377, 12454 ) );
			array_push( $icu, 1452, 1453 );
		}

		if ( version_compare( $pcre_version, '10.43', '<' ) ) {
			// Variable-length lookbehind arrived in PCRE2 10.43.
			array_push( $icu, ...range( 612, 625 ) );
			array_push( $icu, ...range( 1289, 1296 ) );
			array_push( $icu, 1504, 1505 );

			// Earlier versions of \w exclude combining marks.
			array_push( $mysql, 1533, 1534, 1701, 1702, 7923, 7924 );
			if ( 'regexp_like' !== $check ) {
				array_push( $mysql, 1553, 1554, 1557, 1558, 1721, 1722, 1725, 1726 );
			}
			if ( $uses_start ) {
				array_push( $mysql, 7919, 7920 );
			}
			if ( 'regexp_replace' === $check ) {
				array_push( $mysql, 1525, 1526, 1561, 1562, 1693, 1694, 1729, 1730 );
			}
		} else {
			if ( $uses_start ) {
				array_push( $mysql, 7923, 7924 );
			}
			if ( 'regexp_replace' === $check ) {
				array_push( $mysql, 1557, 1558, 1725, 1726 );
			}
		}

		// Since PCRE2 10.45, a caseless \p{Lu} or \p{Ll} matches any cased letter, like ICU.
		if ( version_compare( $pcre_version, '10.45', '<' ) ) {
			array_push( $icu, 41, 43 );
			if ( 'regexp_like' !== $check ) {
				$icu[] = 189;
			}
			if ( $uses_start ) {
				array_push( $icu, 1061, 1063 );
			}
		}

		return array(
			'mysql-server-suite' => $mysql,
			'icu-regextst'       => $icu,
		);
	}

	/**
	 * Run one check on all cases of a source.
	 *
	 * @param string $source The source.
	 * @param string $check  The check to run.
	 * @return string[] A description of each failing case, keyed by case ID.
	 */
	private static function run_check( string $source, string $check ): array {
		$driver   = new WP_MySQL_On_SQLite(
			'mysql-on-sqlite:path=:memory:;dbname=wp',
			null,
			null,
			array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION )
		);
		$failures = array();
		foreach ( self::read_cases( $source ) as $case ) {
			$query  = self::build_query(
				$check,
				$driver->quote( $case['subject'] ),
				$driver->quote( $case['pattern'] ),
				$driver->quote( self::get_template( $case['groups'] ) ),
				$case['match_type']
			);
			$actual = self::run_query( $driver, $query );
			if ( ! self::is_same_result( $case[ $check ], $actual ) ) {
				$failures[ $case['id'] ] = sprintf(
					'%s, expected %s, got %s',
					$query,
					self::format_result( $case[ $check ] ),
					self::format_result( $actual )
				);
			}
		}
		return $failures;
	}

	/**
	 * Run a query and get its single value, its error, or the PHP errors that it caused.
	 *
	 * @return mixed The value as a string or null, an array with "error" and "message",
	 *               or an array with "php_errors".
	 */
	private static function run_query( WP_MySQL_On_SQLite $driver, string $query ) {
		$result     = null;
		$php_errors = array();
		set_error_handler(
			function ( $severity, $message ) use ( &$php_errors ) {
				// Skip errors that are silenced with "@".
				if ( error_reporting() & $severity ) {
					$php_errors[] = $message;
				}
				return true;
			}
		);
		try {
			$value  = $driver->query( $query )->fetchColumn();
			$result = null === $value ? null : (string) $value;
		} catch ( PDOException $e ) {
			$result = array(
				'error'   => $e->errorInfo[1] ?? null,
				'message' => $e->getMessage(),
			);
		} catch ( Throwable $e ) {
			$php_errors[] = get_class( $e ) . ': ' . $e->getMessage();
		} finally {
			restore_error_handler();
		}
		return $php_errors ? array( 'php_errors' => $php_errors ) : $result;
	}

	/**
	 * Check whether a result matches the result from MySQL.
	 *
	 * @param mixed $expected The value or error from MySQL.
	 * @param mixed $actual   The result from run_query().
	 */
	private static function is_same_result( $expected, $actual ): bool {
		if ( is_array( $expected ) ) {
			return is_array( $actual ) && ( $actual['error'] ?? null ) === $expected['error'];
		}
		return ( null === $expected ? null : (string) $expected ) === $actual;
	}

	/**
	 * Format a value or an error for a failure description.
	 *
	 * @param mixed $result The value or error.
	 */
	private static function format_result( $result ): string {
		if ( is_array( $result ) && isset( $result['php_errors'] ) ) {
			return 'PHP errors: ' . implode( ' ', $result['php_errors'] );
		}
		if ( is_array( $result ) ) {
			return sprintf( 'error %s (%s)', $result['error'], $result['message'] );
		}
		return json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
	}
}
