<?php

use PHPUnit\Framework\TestCase;

class WP_MySQL_Parser_Repetition_Tests extends TestCase {
	public function test_large_insert_preserves_row_order_and_separators(): void {
		$rows = '(' . implode( '),(', range( 1, 2000 ) ) . ')';
		$ast  = $this->parse( "INSERT INTO t VALUES $rows ON DUPLICATE KEY UPDATE id = 0" );

		$list = $ast->get_first_descendant_node( 'valueList' );
		$this->assertCount( 2000, $list->get_child_nodes( 'values' ) );
		$this->assertNotNull( $ast->get_first_descendant_node( 'insertUpdateList' ) );

		$actual = '';
		foreach ( $list->get_children() as $child ) {
			$actual .= $child instanceof WP_Parser_Node
				? $child->get_first_descendant_token()->get_bytes()
				: $child->get_bytes();
		}
		$this->assertSame( $rows, $actual );
	}

	public function test_incomplete_row_cannot_be_consumed_as_an_empty_match(): void {
		$this->assertNull( $this->parse( 'INSERT INTO t VALUES (1),(2),' ) );
		$this->assertNull( $this->parse( 'INSERT INTO t VALUES (1),(2),(3' ) );
		$this->assertNull( $this->parse( "INSERT INTO t VALUES (1),(2),('unfinished" ) );
	}

	public function test_alter_database_requires_one_or_more_options(): void {
		$this->assertNull( $this->parse( 'ALTER DATABASE db1' ) );

		$ast = $this->parse( 'ALTER DATABASE db1 CHARACTER SET utf8 COLLATE utf8_general_ci' );
		$this->assertCount( 2, $ast->get_first_descendant_node( 'alterDatabase' )->get_child_nodes( 'createDatabaseOption' ) );
	}

	private function parse( string $sql ): ?WP_Parser_Node {
		$grammar = new WP_Parser_Grammar( include __DIR__ . '/../../src/mysql/mysql-grammar.php' );
		$lexer   = new WP_MySQL_Lexer( $sql );
		$parser  = new WP_MySQL_Parser( $grammar, $lexer->remaining_tokens() );
		return $parser->parse();
	}
}
