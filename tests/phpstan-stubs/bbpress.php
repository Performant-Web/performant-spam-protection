<?php
/**
 * The parts of bbPress that Integrations\BbPress uses, for PHPStan (checked against 2.6.24).
 *
 * @package Performant\SpamProtection
 *
 * phpcs:disable
 */

/** @return object */
function bbpress() {}
/** @return bool */
function bbp_is_topic_edit() {}
/** @return bool */
function bbp_is_reply_edit() {}
/** @param mixed $forum_id @return int */
function bbp_get_forum_id( $forum_id = 0 ) {}
/** @param mixed $topic_id @return int */
function bbp_get_topic_id( $topic_id = 0 ) {}
/** @return bool */
function bbp_has_errors() {}
/** @param string $code @param string $message @param mixed $data @return void */
function bbp_add_error( $code = '', $message = '', $data = '' ) {}
/** @param mixed $forum @return WP_Post|null */
function bbp_get_forum( $forum, $output = OBJECT, $filter = 'raw' ) {}
/** @param mixed $topic @return WP_Post|null */
function bbp_get_topic( $topic, $output = OBJECT, $filter = 'raw' ) {}
/** @param int $forum_id @param bool $check_ancestors @return bool */
function bbp_is_forum_closed( $forum_id = 0, $check_ancestors = true ) {}
/** @param int $topic_id @return bool */
function bbp_is_topic_closed( $topic_id = 0 ) {}
/** @param int $topic_id @return bool */
function bbp_is_topic_pending( $topic_id = 0 ) {}
/** @param int $topic_id @return int */
function bbp_get_topic_forum_id( $topic_id = 0 ) {}
/**
 * @param array<string, mixed> $anonymous_data
 * @param int                  $author_id
 * @param string               $title
 * @param string               $content
 * @param bool|string          $strict
 * @return bool
 */
function bbp_check_for_moderation( $anonymous_data = array(), $author_id = 0, $title = '', $content = '', $strict = false ) {}
/** @return string */
function bbp_get_public_status_id() {}
/** @return string */
function bbp_get_pending_status_id() {}
/** @param array<string, mixed> $topic_data @param array<string, mixed> $topic_meta @return int|false */
function bbp_insert_topic( $topic_data = array(), $topic_meta = array() ) {}
/** @param array<string, mixed> $reply_data @param array<string, mixed> $reply_meta @return int|false */
function bbp_insert_reply( $reply_data = array(), $reply_meta = array() ) {}
/** @return bool */
function bbp_allow_topic_tags( $default = 1 ) {}
/** @return string */
function bbp_get_topic_tag_tax_id() {}
/** @param int $post_id @param array<string, string> $anonymous_data @param string $post_type @return void */
function bbp_update_anonymous_post_author( $post_id = 0, $anonymous_data = array(), $post_type = '' ) {}
