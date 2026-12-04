<?php

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

/*
 * The Facebook feed API for Social Wall, version 1.
 *
 * Four global functions that CFF 5.0 defines too, with the same names and the
 * same answers, so Social Wall makes one branch: function_exists( 'sbfb_api_version' ).
 * The main plugin file requires this file on plugins_loaded at priority 0. CFF 5.0
 * defines the functions when its bootstrap loads, so in the one request where both
 * are loaded (5.0 Pro next to an active 4.x Free) 5.0 answers. Hence each
 * function_exists() guard.
 *
 * Call at init or later. No function checks a capability or returns an access
 * token: they read only published feeds and the posts any visitor of those feeds
 * sees, as the shortcode does.
 *
 * @since SMASH-2953
 */

require_once __DIR__ . '/CFF_Api.php';

if (! function_exists('sbfb_api_version')) {
	/**
	 * The version of this API. 1 is the first. After v1's first release, each
	 * additive change raises it by one. Until that release, v1 is still being
	 * settled, and the keys that sbfb_get_feed_posts() lists as added for Social
	 * Wall belong to v1.
	 *
	 * @return int
	 */
	function sbfb_api_version(): int
	{
		return CustomFacebookFeed\CFF_Api::VERSION;
	}
}

if (! function_exists('sbfb_get_capabilities')) {
	/**
	 * What this site's Facebook plugin does, in place of the extension flags.
	 *
	 * @return array api_version, plugin_version, edition, local_images, pagination, min_wall_version.
	 */
	function sbfb_get_capabilities(): array
	{
		return ( new CustomFacebookFeed\CFF_Api() )->capabilities();
	}
}

if (! function_exists('sbfb_get_feeds')) {
	/**
	 * The published feeds, newest first.
	 *
	 * @param array $args `limit`: at most this many (1-500, default 100).
	 *
	 * @return array Rows of id, name, type and modified. Empty with no feeds.
	 */
	function sbfb_get_feeds(array $args = array()): array
	{
		return ( new CustomFacebookFeed\CFF_Api() )->feeds($args);
	}
}

if (! function_exists('sbfb_get_feed_posts')) {
	/**
	 * One page of a feed's posts, as the feed itself shows them.
	 *
	 * @param int   $feed_id A published feed's id.
	 * @param array $args    `count`: posts wanted (1-100, default the feed's own
	 *                       post count). `cursor`: the `next` of the previous call.
	 *                       `fresh`: a boolean, default false. When true, the call
	 *                       reads the feed's posts without the plugin's cache, as
	 *                       Social Wall's uncached path does. It does not replace
	 *                       the cached posts, so calls without `fresh` still get
	 *                       them until they expire.
	 *                       `fresh` has no rate limit of its own: use it only for
	 *                       an admin action such as "refresh now", and never map
	 *                       visitor requests to it.
	 *                       Any other type of `count`, `cursor` or `fresh` returns
	 *                       `sbfb_invalid_args`.
	 *
	 * @return array|WP_Error `posts` and `next` (a cursor, or null on the last page).
	 *                        `sbfb_source_error` when there are no posts because this
	 *                        call's Graph fetch returned an error that the plugin
	 *                        logged, or while the plugin holds a critical error. The
	 *                        API caches no error, so the same call can be retried.
	 *                        The plugin keeps Graph's error for the feed's cache
	 *                        time, as it does for its own feed, so a repeat within
	 *                        that time makes no request. After a non-critical error
	 *                        such as a rate limit, that repeat answers `posts` empty
	 *                        and `next` null, the same as an empty feed: the error
	 *                        itself comes back only on the call whose fetch failed. A
	 *                        fetch that fails without a logged error, such as a
	 *                        timeout, gives no posts. Free always answers `next`
	 *                        null.
	 *
	 * Keys added to version 1 for Social Wall before its first release, all additive:
	 * - `shared` (bool, on every post): true when Graph's `status_type` is
	 *   `shared_story`. A shared story carries `link` whatever its `type`.
	 * - `media[].pageUrl` (string, optional, video items only): the video's Facebook
	 *   page, for Facebook's own player. A single video takes the attachment's
	 *   `unshimmed_url`, else `target.url`. Each video of a post with several takes
	 *   its sub-attachment's `target.url`, else `unshimmed_url`. Left out when there
	 *   is no URL.
	 * - `text`: the post's message, else its name and description joined by a space
	 *   and trimmed, the same in Free and Pro.
	 * - Free has no events feed. In Pro and CFF 5.0, an event's `createdAt` is its
	 *   Graph `updated_time`, so a consumer sorts and dates events by `event.startAt`.
	 *
	 * Every string in a post is plain data. The consumer escapes it for its output
	 * context, for example with esc_html(), esc_url() or esc_attr().
	 */
	function sbfb_get_feed_posts(int $feed_id, array $args = array())
	{
		return ( new CustomFacebookFeed\CFF_Api() )->feed_posts($feed_id, $args);
	}
}
