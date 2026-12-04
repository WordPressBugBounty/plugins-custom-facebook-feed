<?php

namespace CustomFacebookFeed;

use CustomFacebookFeed\Builder\CFF_Db;

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

/**
 * The public API that Social Wall reads Facebook feeds through, in place of the
 * cff_feeds table and the parse getters. CFF 5.0 and the Pro plugin have the same
 * four functions with the same answers. The functions are in inc/sbfb-api.php.
 * This class does their work with the plugin's own classes and adds no table,
 * option or setting.
 *
 * Free has no events or albums feed, makes no local image copies (CFF_Resizer is
 * a stub here) and shows no Load More. So its posts never carry `event`, `album`
 * or a media `src`, and `next` is always null.
 *
 * @since SMASH-2953
 */
class CFF_Api
{
	/**
	 * The API version. After v1's first release, each additive change raises it by one.
	 */
	public const VERSION = 1;

	public const FEEDS_LIMIT = 100;
	public const FEEDS_LIMIT_MAX = 500;
	public const COUNT_MAX = 100;

	/**
	 * Remote pages one call may fetch, as CFF_Feed_Pro's own max_api_calls.
	 */
	public const MAX_FETCHES = 10;

	public const ALT_MAX_LENGTH = 100;
	public const DEFAULT_ALT = 'Image attachment';

	/**
	 * The answer of sbfb_get_capabilities().
	 *
	 * @return array api_version, plugin_version, edition, local_images, pagination, min_wall_version.
	 */
	public function capabilities()
	{
		return array(
			'api_version'      => self::VERSION,
			'plugin_version'   => CFFVER,
			'edition'          => CFF_Utils::cff_is_pro_version() ? 'pro' : 'free',
			'local_images'     => false,
			'pagination'       => false,
			'min_wall_version' => '',
		);
	}

	/**
	 * The answer of sbfb_get_feeds(): published feeds, newest first.
	 *
	 * @param array $args `limit`, 1-500, default 100.
	 *
	 * @return array Rows of id, name, type and modified.
	 */
	public function feeds($args)
	{
		if (! $this->ready()) {
			return array();
		}
		$limit = isset($args['limit']) && is_int($args['limit']) ? $args['limit'] : self::FEEDS_LIMIT;
		$limit = max(1, min(self::FEEDS_LIMIT_MAX, $limit));

		$rows = array();
		foreach ((array) $this->feed_rows() as $row) {
			if (is_array($row) && isset($row['status']) && 'publish' === $row['status']) {
				$rows[] = $row;
			}
		}
		usort(
			$rows,
			function ($a, $b) {
				$by_date = strcmp((string) $b['last_modified'], (string) $a['last_modified']);
				return 0 !== $by_date ? $by_date : (int) $b['id'] - (int) $a['id'];
			}
		);

		return array_map(array( __CLASS__, 'feed_row' ), array_slice($rows, 0, $limit));
	}

	/**
	 * The answer of sbfb_get_feed_posts(): one page of a feed's posts. Free has one page.
	 *
	 * @param int   $feed_id A published feed's id.
	 * @param array $args    `count` (1-100), `cursor`, and `fresh` (a boolean: skip v4's cache).
	 *
	 * @return array|\WP_Error `posts` and `next`, or the error.
	 */
	public function feed_posts($feed_id, $args)
	{
		if (! $this->ready()) {
			return self::error(
				'sbfb_not_ready',
				__('The Facebook plugin has not loaded yet. Call at init or later.', 'custom-facebook-feed')
			);
		}
		$count = isset($args['count']) ? $args['count'] : null;
		$cursor = isset($args['cursor']) ? $args['cursor'] : null;
		$fresh = isset($args['fresh']) ? $args['fresh'] : false;
		if (! self::valid_args($count, $cursor) || ! is_bool($fresh)) {
			return self::error(
				'sbfb_invalid_args',
				__(
					'count must be an integer from 1 to 100, cursor a string, and fresh a boolean.',
					'custom-facebook-feed'
				)
			);
		}

		$record = $feed_id > 0 ? $this->feed_record($feed_id) : null;
		if (! is_array($record) || ! isset($record['status']) || 'publish' !== $record['status']) {
			return self::not_found();
		}

		// Free never hands out a cursor, so any cursor is someone else's.
		if (null !== $cursor) {
			return self::error(
				'sbfb_invalid_cursor',
				__('This cursor is not one of this feed\'s.', 'custom-facebook-feed')
			);
		}

		$settings = $this->feed_settings($feed_id);
		if (null === $settings) {
			return self::not_found();
		}
		if (null === $count) {
			$count = self::default_count($settings);
		}

		// `fresh` reads through v4's uncached path, as Social Wall 2.4.5 does. That path
		// reads no cache entry and writes only v4's `*` entry and its backup, so the
		// cached posts that other calls read stay as they were.
		$feed = $fresh ? $this->fresh_feed($feed_id) : $this->new_feed($feed_id);
		$log = $this->error_log();
		$raw = self::collect($feed, $settings, $feed_id, $count);
		// No posts is an error when this call's fetch recorded one (v4's error log
		// changed), as in Pro, or while v4 holds a critical error. The API caches no
		// error, so the same call can be tried again. v4 keeps Graph's error for the
		// feed's cache time, though. After a non-critical error such as a rate limit,
		// a repeat call within the cache time answers `posts: []` and `next: null`,
		// the same as an empty feed. The error itself comes back only on the call
		// whose fetch failed.
		if (array() === $raw && ( $log !== $this->error_log() || $this->source_failed() )) {
			return self::error(
				'sbfb_source_error',
				__(
					'Facebook did not return this feed\'s posts. The feed\'s own error message says why.',
					'custom-facebook-feed'
				)
			);
		}

		$feed_type = self::feed_type($settings);
		$posts = array();
		foreach ($raw as $one) {
			$posts[] = self::post($one, $feed_type);
		}

		return array(
			'posts' => $posts,
			'next'  => null,
		);
	}

	/**
	 * Fetch posts through CFF_Feed_Pro, as Social Wall's own loop does, and keep the first $count.
	 *
	 * @param object $feed     A CFF_Feed_Pro.
	 * @param array  $settings The feed's settings.
	 * @param int    $feed_id  The feed id.
	 * @param int    $count    Posts wanted.
	 *
	 * @return array Graph posts as arrays.
	 */
	public static function collect($feed, $settings, $feed_id, $count)
	{
		$fetches = 0;
		while ($fetches < self::MAX_FETCHES && $feed->need_posts($count) && $feed->can_get_more_posts()) {
			$feed->add_remote_posts($settings, $feed_id);
			$fetches++;
		}
		$all = json_decode(wp_json_encode(array_values((array) $feed->get_post_data())), true);
		return is_array($all) ? array_slice($all, 0, $count) : array();
	}

	/**
	 * One feed row of sbfb_get_feeds() from a cff_feeds row.
	 *
	 * @param array $row A cff_feeds row.
	 *
	 * @return array
	 */
	public static function feed_row($row)
	{
		$settings = isset($row['settings']) ? json_decode((string) $row['settings'], true) : null;

		return array(
			'id'       => (int) $row['id'],
			'name'     => isset($row['feed_name']) ? (string) $row['feed_name'] : '',
			'type'     => self::feed_type(is_array($settings) ? $settings : array()),
			'modified' => self::utc((string) $row['last_modified']),
		);
	}

	/**
	 * The API feed type of v4 feed settings, as CFF 5.0's migration maps it.
	 *
	 * @param array $settings Saved or processed feed settings.
	 *
	 * @return string
	 */
	public static function feed_type($settings)
	{
		$feedtype = isset($settings['feedtype']) && is_string($settings['feedtype']) ? $settings['feedtype'] : '';
		$type = isset($settings['type']) && is_string($settings['type']) ? $settings['type'] : '';
		if ('reviews' === $feedtype || 'review' === $type || 'reviews' === $type) {
			return 'reviews';
		}
		$album = isset($settings['albumactive']) ? $settings['albumactive'] : false;
		if ('singlealbum' === $feedtype || in_array($album, array( true, 'on', 'true', 1, '1' ), true)) {
			return 'photos';
		}
		if (in_array($feedtype, array( 'timeline', 'photos', 'videos', 'albums', 'events' ), true)) {
			return $feedtype;
		}
		return 'timeline';
	}

	/**
	 * One post of sbfb_get_feed_posts() from a Graph post (version 1 of the post shape).
	 * CFF_Parse has no count, media or author getters for a post, so those keys are read
	 * here, from the same Graph keys the Pro getters read.
	 *
	 * @param array  $p         A Graph post, decoded to arrays.
	 * @param string $feed_type The feed's API type.
	 *
	 * @return array
	 */
	public static function post($p, $feed_type)
	{
		$attachments = CFF_Parse::get_attachments($p);
		$attachment = isset($attachments[0]) && is_array($attachments[0]) ? $attachments[0] : array();
		$type = self::type($p, $attachment, $feed_type);
		$text = self::text($p);

		$post = array(
			'id'        => (string) CFF_Parse::get_post_id($p),
			'type'      => $type,
			'createdAt' => self::utc(self::str($p, 'created_time')),
			'permalink' => (string) CFF_Parse::get_permalink($p),
			'text'      => $text,
			'author'    => self::author($p),
			'media'     => self::media($p, $type, $attachment, $text),
			'stats'     => array(
				'reactions' => self::total($p, 'likes'),
				'comments'  => self::total($p, 'comments'),
				'shares'    => isset($p['shares']['count']) ? (int) $p['shares']['count'] : 0,
			),
			'shared'    => 'shared_story' === self::str($p, 'status_type'),
		);

		$link = self::link($type, $attachment, $post['shared']);
		if (null !== $link) {
			$post['link'] = $link;
		}

		if ('videos' === $feed_type && '' !== self::str($p, 'title')) {
			$post['title'] = self::str($p, 'title');
		}

		return $post;
	}

	/**
	 * Whether v4 has set itself up (Custom_Facebook_Feed::init()).
	 *
	 * @return bool
	 */
	protected function ready()
	{
		return function_exists('cff_main') && isset(\cff_main()->cff_error_reporter);
	}

	/**
	 * Every row of the cff_feeds table.
	 *
	 * @return array
	 */
	protected function feed_rows()
	{
		return CFF_Db::all_feeds_query();
	}

	/**
	 * The feed's row of the cff_feeds table.
	 *
	 * @param int $feed_id The feed id.
	 *
	 * @return array|null
	 */
	protected function feed_record($feed_id)
	{
		$rows = CFF_Db::feeds_query(array( 'id' => $feed_id ));
		return is_array($rows) && isset($rows[0]) ? $rows[0] : null;
	}

	/**
	 * The feed's processed settings.
	 *
	 * For an editor or admin, cff_get_processed_options() prints a notice when the feed
	 * has no source. The API answers with data only, so this drops that text.
	 *
	 * @param int $feed_id The feed id.
	 *
	 * @return array|null The settings, or null when v4 finds no such feed.
	 */
	protected function feed_settings($feed_id)
	{
		$shortcode = $this->shortcode();
		ob_start();
		try {
			$options = $shortcode->cff_get_processed_options(array( 'feed' => $feed_id ));
		} finally {
			ob_end_clean();
		}
		return is_array($options) && ! isset($options['feederror']) ? $options : null;
	}

	/**
	 * The plugin's own CFF_Shortcode. A new CFF_Shortcode binds [custom-facebook-feed]
	 * to itself, so this makes one only when the plugin has none yet.
	 *
	 * @return CFF_Shortcode
	 */
	protected function shortcode()
	{
		$main = function_exists('cff_main') ? \cff_main() : null;
		$shortcode = isset($main->cff_shortcode) ? $main->cff_shortcode : null;
		return $shortcode instanceof CFF_Shortcode ? $shortcode : new CFF_Shortcode();
	}

	/**
	 * The feed, read through v4's cache (not the customizer's uncached path).
	 *
	 * The cache entry is v4's legacy transient, named from the feed's settings, and
	 * its one-year backup. CFF_Feed_Pro::add_remote_posts() gives v4 no shortcode
	 * attributes, so v4 cannot use the feed id as the key. A feed shown with
	 * [custom-facebook-feed feed=N] keeps its posts under the feed id instead. So the
	 * API and that feed each fetch once per cache time. A second API call within
	 * the cache time reads the transient and makes no Graph request.
	 *
	 * @param int $feed_id The feed id.
	 *
	 * @return CFF_Feed_Pro
	 */
	protected function new_feed($feed_id)
	{
		return new CFF_Feed_Pro('*' . $feed_id);
	}

	/**
	 * The feed for a `fresh` call: v4's uncached path, which Social Wall 2.4.5 uses.
	 *
	 * @param int $feed_id The feed id.
	 *
	 * @return CFF_Feed_Pro
	 */
	protected function fresh_feed($feed_id)
	{
		return new CFF_Feed_Pro('*' . $feed_id, true);
	}

	/**
	 * The error log v4 keeps: one line per error it recorded, the last ten. A fetch
	 * that fails adds a line (CFF_Error_Reporter::add_error()), so a log that changed
	 * across a fetch means that fetch recorded an error.
	 *
	 * @return array
	 */
	protected function error_log()
	{
		$errors = \cff_main()->cff_error_reporter->get_errors();
		return isset($errors['error_log']) && is_array($errors['error_log']) ? $errors['error_log'] : array();
	}

	/**
	 * Whether v4 recorded an error that stops its own feed showing posts.
	 *
	 * @return bool
	 */
	protected function source_failed()
	{
		return \cff_main()->cff_error_reporter->are_critical_errors();
	}

	/**
	 * Whether `count` is null or an int from 1 to 100, and `cursor` null or a string.
	 *
	 * @param mixed $count  The `count` argument.
	 * @param mixed $cursor The `cursor` argument.
	 *
	 * @return bool
	 */
	private static function valid_args($count, $cursor)
	{
		if (null !== $count && ( ! is_int($count) || $count < 1 || $count > self::COUNT_MAX )) {
			return false;
		}
		return null === $cursor || is_string($cursor);
	}

	/**
	 * The posts a page has when the caller gives no `count`: the feed's own post count.
	 *
	 * @param array $settings The feed's settings.
	 *
	 * @return int
	 */
	private static function default_count($settings)
	{
		$num = isset($settings['num']) ? (int) $settings['num'] : 0;
		return $num > 0 ? min(self::COUNT_MAX, $num) : 5;
	}

	/**
	 * A WP_Error with a fixed message.
	 *
	 * @param string $code    The error code.
	 * @param string $message Fixed text.
	 *
	 * @return \WP_Error
	 */
	private static function error($code, $message)
	{
		return new \WP_Error($code, $message);
	}

	/**
	 * The error for an id that no published feed has.
	 *
	 * @return \WP_Error
	 */
	private static function not_found()
	{
		return self::error(
			'sbfb_feed_not_found',
			__('No published Facebook feed has this id.', 'custom-facebook-feed')
		);
	}

	/**
	 * The post's author. CFF_Parse's get_name() and get_avatar() read a page header,
	 * so the name and avatar come from the post's own `from`.
	 *
	 * @param array $p A Graph post.
	 *
	 * @return array
	 */
	private static function author($p)
	{
		$from_id = CFF_Parse::get_from_id($p);
		$author = array(
			'id'   => empty($from_id) ? '' : (string) $from_id,
			'name' => isset($p['from']['name']) ? (string) $p['from']['name'] : '',
			'url'  => (string) CFF_Parse::get_from_link($p),
		);
		if (isset($p['from']['picture']['data']['url']) && '' !== $p['from']['picture']['data']['url']) {
			$author['avatarUrl'] = (string) $p['from']['picture']['data']['url'];
		}
		return $author;
	}

	/**
	 * A summary count Graph gives for a post (likes or comments), else 0.
	 *
	 * @param array  $p   A Graph post.
	 * @param string $key `likes` or `comments`.
	 *
	 * @return int
	 */
	private static function total($p, $key)
	{
		return isset($p[ $key ]['summary']['total_count']) ? (int) $p[ $key ]['summary']['total_count'] : 0;
	}

	/**
	 * The link card of a `link` or `event` post, or of a shared story of any type,
	 * with a URL.
	 *
	 * @param string $type       The post type.
	 * @param array  $attachment attachments.data[0], or empty.
	 * @param bool   $shared     Whether the post is a shared story.
	 *
	 * @return array|null
	 */
	private static function link($type, $attachment, $shared)
	{
		$url = (string) CFF_Parse::get_attachment_unshimmed_url($attachment);
		if (( ! $shared && 'link' !== $type && 'event' !== $type ) || '' === $url) {
			return null;
		}
		$link = array(
			'url'   => $url,
			'title' => (string) CFF_Parse::get_attachment_title($attachment),
		);
		$description = (string) CFF_Parse::get_attachment_description($attachment);
		if ('' !== $description) {
			$link['description'] = $description;
		}
		if (isset($attachment['media']['image']['src'])) {
			$link['imageUrl'] = (string) $attachment['media']['image']['src'];
		}
		return $link;
	}

	/**
	 * The post type, by CFF 5.0's rule over attachments.data[0], else the item's own shape.
	 *
	 * @param array  $p          A Graph post.
	 * @param array  $attachment attachments.data[0], or empty.
	 * @param string $feed_type  The feed's API type.
	 *
	 * @return string
	 */
	private static function type($p, $attachment, $feed_type)
	{
		if ('reviews' === $feed_type) {
			return 'review';
		}
		if (array() === $attachment) {
			return self::type_without_attachment($p, $feed_type);
		}

		$media_type = self::str($attachment, 'media_type');
		$url = (string) CFF_Parse::get_attachment_unshimmed_url($attachment);
		$has_subs = array() !== CFF_Parse::get_sub_attachments($p);
		switch ($media_type) {
			case 'photo':
				return $has_subs ? 'album' : 'photo';
			case 'album':
				return 'album';
			case 'link':
				if (false !== strpos($url, 'facebook.com/events/') && false === strpos($url, 'permalink/')) {
					return 'event';
				}
				return false !== strpos($url, 'sale_post_id') && $has_subs ? 'album' : 'link';
			case 'video':
				return 'video';
			case 'event':
				return 'event';
			default:
				return '' !== $url ? 'link' : 'status';
		}
	}

	/**
	 * The type of an item with no attachment, from the shape get_status_type() reads.
	 *
	 * @param array  $p         A Graph item.
	 * @param string $feed_type The feed's API type.
	 *
	 * @return string
	 */
	private static function type_without_attachment($p, $feed_type)
	{
		if (isset($p['start_time'])) {
			return 'event';
		}
		if (isset($p['images'])) {
			return 'photo';
		}
		if (isset($p['format']) || 'videos' === $feed_type) {
			return 'video';
		}
		if (isset($p['cover_photo'])) {
			return 'album';
		}
		return 'status';
	}

	/**
	 * The post's photos and videos: an album's sub-attachments (products skipped),
	 * else the one attachment, else the item's full_picture.
	 *
	 * @param array  $p          A Graph post.
	 * @param string $type       The post type.
	 * @param array  $attachment attachments.data[0], or empty.
	 * @param string $text       The post text, for the first alt.
	 *
	 * @return array
	 */
	private static function media($p, $type, $attachment, $text)
	{
		$first_alt = self::alt($text);
		$full = self::str($p, 'full_picture');
		$is_media_type = in_array($type, array( 'photo', 'album', 'video' ), true);

		$media = array();
		$subs = 'album' === $type ? (array) CFF_Parse::get_sub_attachments($p) : array();
		if (array() !== $subs) {
			foreach ($subs as $sub) {
				$sub_type = (string) CFF_Parse::get_sub_attachment_type($sub);
				if (
					! is_array($sub)
					|| false !== strpos($sub_type, 'product')
					|| ! isset($sub['media']['image']['src'])
				) {
					continue;
				}
				$alt = array() === $media ? $first_alt : self::DEFAULT_ALT;
				$media[] = self::media_item('video' === $sub_type ? 'video' : 'photo', $sub, $alt, true);
			}
		} elseif ($is_media_type && isset($attachment['media']['image']['src'])) {
			$media[] = self::media_item('video' === $type ? 'video' : 'photo', $attachment, $first_alt, false);
		} elseif ($is_media_type && array() === $attachment && '' !== $full) {
			$media[] = array(
				'kind' => 'video' === $type ? 'video' : 'photo',
				'url'  => $full,
				'alt'  => $first_alt,
			);
		}

		if (isset($media[0]) && '' !== $full) {
			$media[0]['fullUrl'] = $full;
		}
		return $media;
	}

	/**
	 * One media item from an attachment or sub-attachment.
	 *
	 * @param string $kind       `photo` or `video`.
	 * @param array  $attachment The attachment, which has media.image.src.
	 * @param string $alt        The alt text.
	 * @param bool   $is_sub     Whether it is a sub-attachment, for the video's page URL.
	 *
	 * @return array
	 */
	private static function media_item($kind, $attachment, $alt, $is_sub)
	{
		$image = $attachment['media']['image'];
		$item = array(
			'kind' => $kind,
			'url'  => (string) $image['src'],
			'alt'  => $alt,
		);
		foreach (array( 'width', 'height' ) as $key) {
			if (isset($image[ $key ]) && is_int($image[ $key ]) && $image[ $key ] > 0) {
				$item[ $key ] = $image[ $key ];
			}
		}
		$source = isset($attachment['media']['source']) ? (string) $attachment['media']['source'] : '';
		if ('video' === $kind && self::playable($source)) {
			$item['videoUrl'] = $source;
		}
		$page_url = 'video' === $kind ? self::video_page_url($attachment, $is_sub) : '';
		if ('' !== $page_url) {
			$item['pageUrl'] = $page_url;
		}
		return $item;
	}

	/**
	 * The Facebook page of a video, for Facebook's own player: a single video's
	 * unshimmed_url, else its target.url, and a sub-attachment's target.url, else its
	 * unshimmed_url. Empty when the attachment has neither.
	 *
	 * @param array $attachment The attachment or sub-attachment.
	 * @param bool  $is_sub     Whether it is a sub-attachment.
	 *
	 * @return string
	 */
	private static function video_page_url($attachment, $is_sub)
	{
		$target = isset($attachment['target']) && is_array($attachment['target'])
			? self::str($attachment['target'], 'url')
			: '';
		$unshimmed = self::str($attachment, 'unshimmed_url');
		if ($is_sub) {
			return '' !== $target ? $target : $unshimmed;
		}
		return '' !== $unshimmed ? $unshimmed : $target;
	}

	/**
	 * A post's text: its message, else its name and description joined by a space and
	 * trimmed. Free and Pro answer the same, by Pro's rule (CFF_Parse_Pro::get_message()).
	 * Only the API reads this, so how v4 shows a post does not change.
	 *
	 * @param array $p A Graph post.
	 *
	 * @return string
	 */
	private static function text($p)
	{
		if (isset($p['message']) && is_scalar($p['message'])) {
			return (string) $p['message'];
		}
		return trim(self::str($p, 'name') . ' ' . self::str($p, 'description'));
	}

	/**
	 * Whether a source is a video file a player can play (not a DASH manifest).
	 *
	 * @param string $source A video source URL.
	 *
	 * @return bool
	 */
	private static function playable($source)
	{
		return '' !== $source && false === stripos((string) wp_parse_url($source, PHP_URL_PATH), '.mpd');
	}

	/**
	 * The text cut at a word to at most 100 characters, else the default alt.
	 *
	 * @param string $text The post text.
	 *
	 * @return string
	 */
	private static function alt($text)
	{
		$text = trim((string) preg_replace('/\s+/u', ' ', $text));
		if ('' === $text) {
			return self::DEFAULT_ALT;
		}
		if (mb_strlen($text, 'UTF-8') <= self::ALT_MAX_LENGTH) {
			return $text;
		}
		$cut = mb_substr($text, 0, self::ALT_MAX_LENGTH + 1, 'UTF-8');
		$space = strrpos($cut, ' ');
		if (false === $space || 0 === $space) {
			return rtrim(mb_substr($cut, 0, self::ALT_MAX_LENGTH, 'UTF-8'));
		}
		return rtrim(substr($cut, 0, $space));
	}

	/**
	 * A time as ISO 8601 in UTC, or '' when unreadable.
	 *
	 * @param string $time A Graph or MySQL time.
	 *
	 * @return string
	 */
	private static function utc($time)
	{
		if ('' === $time) {
			return '';
		}
		try {
			$date = new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
		} catch (\Exception $e) {
			return '';
		}
		return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
	}

	/**
	 * A string value of the post, or ''.
	 *
	 * @param array  $p   A Graph post.
	 * @param string $key The key.
	 *
	 * @return string
	 */
	private static function str($p, $key)
	{
		return isset($p[ $key ]) && is_scalar($p[ $key ]) ? (string) $p[ $key ] : '';
	}
}
