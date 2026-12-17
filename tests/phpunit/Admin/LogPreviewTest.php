<?php
/**
 * The log row's sender and preview line (SPEC §6 F3).
 *
 * @package Performant\SpamProtection
 */

namespace Performant\SpamProtection\Tests\Admin;

use Performant\SpamProtection\Admin\LogPreview;
use Performant\SpamProtection\Admin\LogTable;
use WP_UnitTestCase;

/**
 * Covers Admin\LogPreview, with one row per shape an integration stores (its fields()).
 */
class LogPreviewTest extends WP_UnitTestCase {

	/**
	 * Each integration's stored fields, and the sender and text the log shows.
	 *
	 * @return array<string, array{0: array<mixed>, 1: string, 2: string}>
	 */
	public static function shapes(): array {
		return array(
			'comment'                  => array(
				array(
					'author'  => 'Jane',
					'email'   => 'jane@example.com',
					'url'     => 'https://example.com',
					'comment' => 'Nice post',
					'post_id' => 12,
					'parent'  => 0,
				),
				'Jane · jane@example.com',
				'Nice post',
			),
			'registration'             => array(
				array(
					'user_login' => 'bob',
					'user_email' => 'bob@example.com',
				),
				'bob · bob@example.com',
				'',
			),
			'bbPress topic'            => array(
				array(
					'title'    => 'Cheap pills',
					'content'  => 'Buy them here',
					'tags'     => 'pills',
					'forum_id' => 3,
					'user_id'  => 4,
				),
				'',
				'Buy them here',
			),
			'bbPress topic, no body'   => array(
				array(
					'title'    => 'Cheap pills',
					'content'  => '',
					'tags'     => 'a much longer tag list than the title',
					'forum_id' => 3,
					'user_id'  => 0,
					'name'     => 'Anon',
					'email'    => 'anon@example.com',
					'website'  => '',
				),
				'Anon · anon@example.com',
				'Cheap pills',
			),
			'bbPress reply'            => array(
				array(
					'content'  => 'Me too',
					'topic_id' => 7,
					'reply_to' => 0,
					'user_id'  => 4,
				),
				'',
				'Me too',
			),
			'CF7 default form'         => array(
				array(
					'your-name'    => 'Sam',
					'your-email'   => 'sam@example.com',
					'your-subject' => 'Hello',
					'your-message' => 'Please call me back',
				),
				'Sam · sam@example.com',
				'Please call me back',
			),
			'CF7 custom names'         => array(
				array(
					'full-name' => 'Sam Smith',
					'mail'      => 'sam.smith.long.address@example.com',
					'enquiry'   => 'Do you ship abroad?',
				),
				'sam.smith.long.address@example.com',
				'Do you ship abroad?',
			),
			'WPForms'                  => array(
				array(
					'0' => array(
						'id'    => 0,
						'name'  => 'Name',
						'type'  => 'name',
						'value' => 'Jo Bloggs',
					),
					'1' => array(
						'id'    => 1,
						'name'  => 'Email',
						'type'  => 'email',
						'value' => 'jo.bloggs.long.address@example.com',
					),
					'2' => array(
						'id'    => 2,
						'name'  => 'Comment or Message',
						'type'  => 'textarea',
						'value' => 'I would like a quote',
					),
				),
				'jo.bloggs.long.address@example.com',
				'I would like a quote',
			),
			'Fluent Forms'             => array(
				array(
					'names'   => array(
						'first_name' => 'First',
						'last_name'  => 'Last',
					),
					'email'   => 'first@example.com',
					'subject' => 'Hi',
					'message' => 'Hello there',
				),
				'First Last · first@example.com',
				'Hello there',
			),
			'nothing that can be read' => array(
				array( 'list' => array( 'a', 'b' ) ),
				'',
				'',
			),
		);
	}

	/**
	 * The sender and the text for each stored shape.
	 *
	 * @dataProvider shapes
	 *
	 * @param array<mixed> $fields Stored fields.
	 * @param string       $who    The sender line.
	 * @param string       $text   The preview line.
	 */
	public function test_each_form_has_a_sender_and_a_preview( array $fields, string $who, string $text ) {
		$this->assertSame(
			array(
				'who'  => $who,
				'text' => $text,
			),
			LogPreview::of( $fields )
		);
	}

	public function test_a_long_text_is_cut_with_an_ellipsis() {
		$preview = LogPreview::of( array( 'message' => str_repeat( 'é', LogTable::PREVIEW + 5 ) ) );
		$this->assertSame( str_repeat( 'é', LogTable::PREVIEW ) . '…', $preview['text'] );
	}
}
