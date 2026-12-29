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
		$mysql_ranges = array(

			// ICU allows a hyphen next to a POSIX class, including subtraction in [[:digit:]-[:alpha:]].
			range( 9591, 9616 ),
			range( 9649, 9662 ),
			range( 9665, 9668 ),

			// PCRE rejects named characters such as \N{latin small letter a}.
			range( 12325, 12376 ),

			// PCRE rejects ICU's long property names Lowercase_letter and Uppercase_letter.
			range( 12455, 12510 ),

			// The driver reports 1105 for an empty pattern. MySQL reports 3685.
			range( 12589, 12612 ),
		);

		$icu_ranges = array(

			// PCRE rejects ICU's inline d, w and u flags.
			range( 133, 136 ),
			range( 146, 149 ),
			range( 219, 224 ),
			range( 227, 234 ),
			range( 564, 567 ),
			array( 1506, 1507 ),

			// With the x flag, ICU ignores spaces inside [x y z]. PCRE includes them in the set.
			array( 590, 591 ),

			// PCRE rejects ICU's \u and \U code point escapes, including UTF-16 surrogate pairs.
			array( 329, 330, 935, 936, 1247, 1248, 1318, 1319, 1490, 1491 ),
			range( 373, 378 ),
			range( 580, 583 ),
			range( 715, 720 ),
			range( 1364, 1367 ),
			range( 1466, 1485 ),
			range( 2768, 2779 ),
			range( 3338, 3345 ),
			range( 3396, 3403 ),
			range( 3518, 3525 ),
			range( 3538, 3545 ),
			range( 3606, 3611 ),
			range( 3836, 3839 ),

			// PCRE rejects this combination of ICU code point escapes, nested sets and the inline d flag.
			array( 843, 844 ),

			// ICU resolves Unicode character names in \N{...}.
			range( 383, 386 ),
			range( 626, 633 ),
			array( 1057, 1058, 1065, 1066 ),

			// ICU reads up to three octal digits after \0. PCRE counts the leading zero.
			array( 705, 706, 709, 710 ),

			// ICU requires an octal digit after \0. PCRE accepts a bare \0 as NUL.
			range( 711, 714 ),

			// ICU reads \z inside a set and the unrecognized escapes \j and \Y as literal letters.
			range( 365, 368 ),
			range( 725, 728 ),
			range( 1137, 1140 ),

			// Inside a set, ICU reads \b as the letter b. PCRE reads it as backspace.
			array( 209, 210 ),

			// ICU accepts standalone [:name:] classes such as [:digit:] and [:Lu:].
			array( 165, 166, 941, 942, 1133, 1134 ),
			range( 931, 934 ),

			// ICU supports nested sets, intersection and subtraction, as in [a-z&&[cde]].
			range( 387, 400 ),
			array( 584, 585, 965, 966, 981, 982, 985, 986, 997, 998, 1199, 1200 ),
			range( 975, 978 ),
			range( 1001, 1012 ),
			range( 1015, 1024 ),
			array( 1027, 1028, 1031, 1032, 1035, 1036, 1039, 1040, 1043, 1044 ),
			range( 1047, 1052 ),

			// PCRE accepts malformed ICU sets, including [--] and an intersection with no right operand.
			array( 951, 952, 967, 968, 979, 980, 995, 996 ),

			// Both reject these invalid sets and ranges. The driver reports 1105 instead of 3688 or 3696.
			array( 963, 964, 969, 970, 993, 994, 1055, 1056, 1141, 1142 ),

			// PCRE rejects these ICU property names, including InBasicLatin, javaDigit, IsLetter and all.
			range( 1081, 1132 ),
			array( 1135, 1136 ),
			range( 1370, 1435 ),
			range( 1438, 1441 ),
			range( 1454, 1459 ),

			// For invalid class and property names, MySQL reports 3685 and the driver reports 1105.
			array( 949, 950, 1436, 1437 ),
			range( 1442, 1451 ),

			// ICU can match one character against several when ignoring case, as in ß and ss.
			range( 538, 547 ),
			array( 1221, 1222, 1231, 1232, 1259, 1260, 1263, 1264 ),
			range( 1225, 1228 ),
			range( 1239, 1242 ),
			range( 1249, 1256 ),

			// PCRE accepts an underscore in a capture name. MySQL reports 3887.
			array( 520, 521 ),

			// A capture name starting with a digit raises 1105 instead of 3688.
			array( 522, 523 ),

			// Duplicate capture names raise 1105 instead of 3887.
			array( 524, 525 ),

			// Empty patterns raise 1105 instead of 3685.
			range( 1179, 1182 ),

			// ICU accepts the quantified end anchor $*. PCRE rejects it.
			array( 1185, 1186 ),

			// Lookbehinds with unbounded or excessive lengths raise 1105 instead of 3695.
			array( 1301, 1302, 1330, 1331, 1332, 1333, 1338, 1339 ),

			// Repeat counts above the ICU limit raise 1105 instead of 4007.
			range( 1334, 1337 ),

			// Unbalanced parentheses raise 1105 instead of 3691.
			array( 1494, 1495, 1508, 1509 ),
		);

		$mysql = array_merge( ...$mysql_ranges );
		$icu   = array_merge( ...$icu_ranges );

		if ( 'regexp_like' !== $check ) {

			// Nested sets and set operations match in both engines, but select different text.
			array_push( $icu, 953, 954, 999, 1000, 1013, 1014, 1025, 1026, 1041, 1042 );
		}

		if ( $uses_start ) {

			// ICU's caseless backreference can match ß against ss, so the match starts earlier.
			array_push( $icu, 1261, 1262 );
		}

		if ( $uses_end ) {

			// ICU matches ß against ss in a(ß?)+, extending the match.
			array_push( $icu, 1243, 1244 );

			// ICU's \w includes the zero-width joiner and non-joiner inside the word.
			array_push( $icu, ...range( 1267, 1272 ) );

			// The driver expands the subject 2002-4-30 to 2002-04-30 before matching.
			array_push( $icu, 3508, 3509 );
		}

		if ( 'regexp_replace' === $check ) {

			// ICU's \w includes vowel signs that PCRE excludes.
			array_push( $mysql, 1529, 1530, 1697, 1698 );

			// PCRE also replaces an end anchor between CR and LF.
			array_push( $mysql, 8349, 8350 );
			array_push( $icu, 879, 880, 881, 882, 895, 896 );

			// In dotall mode, ICU replaces CRLF as one match and PCRE replaces each character.
			$icu[] = 919;

			// ICU's \X keeps the Devanagari cluster स्ते together.
			array_push( $mysql, 12579, 12580 );

			// Combining marks and a zero-width joiner change where \b finds word boundaries.
			array_push( $icu, 217, 218, 1170, 1171 );

			// The driver converts an invalid datetime subject to 0000-00-00 00:00:00.
			array_push( $icu, 1872, 1873 );
		}

		if ( version_compare( $pcre_version, '10', '>=' ) ) {

			// PCRE2 rejects the hyphen after a POSIX class in [[:digit:]-z] and [[:digit:]-[:alpha:]].
			array_push( $mysql, ...range( 9617, 9648 ) );
			array_push( $mysql, 9663, 9664 );

			// PCRE2 also rejects ICU's set subtraction in [\w--b-c].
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

		if ( version_compare( $pcre_version, '10.40', '<' ) ) {

			// Earlier versions reject these binary Unicode properties, including Alphabetic.
			array_push( $mysql, ...range( 12377, 12454 ) );

			// Earlier versions reject the Javanese script alias in \p{java}.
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

			// PCRE2 now includes nonspacing marks in \w, but still excludes Tamil spacing vowel signs.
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
