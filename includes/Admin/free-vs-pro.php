<?php
/**
 * What MediaVerse Pro adds: use cases, then every feature with its benefit. Pro has every row.
 *
 * Keep each line true to the docs in docs/website/.
 *
 * @package WPMediaVerse
 */

defined( 'ABSPATH' ) || exit;

return array(
	'pro'    => 'MediaVerse Pro',
	'intro'  => __( 'You have MediaVerse Free, a complete media community. Pro adds contests, documents, cloud storage and more layouts.', 'wpmediaverse' ),
	'docs'   => 'https://wpmediaverse.com/docs/',
	'uses'   => array(
		array( 'trophy', __( 'Run photo contests', 'wpmediaverse' ), __( 'Set a theme, let members compete one against one or in a tournament, and show the winners.', 'wpmediaverse' ) ),
		array( 'image', __( 'Give creators a better stage', 'wpmediaverse' ), __( 'Show work the way Instagram, Pinterest, Flickr or Dribbble does.', 'wpmediaverse' ) ),
		array( 'folder', __( 'Share documents safely', 'wpmediaverse' ), __( 'Members keep files in folders, share them with chosen people and take access back later.', 'wpmediaverse' ) ),
		array( 'cloud', __( 'Stop filling your server', 'wpmediaverse' ), __( 'Keep photos and videos on Amazon S3, Cloudflare R2, DigitalOcean Spaces or BunnyCDN.', 'wpmediaverse' ) ),
		array( 'chart', __( 'See what people watch', 'wpmediaverse' ), __( 'Follow views, engagement and trends for the site and for a single item.', 'wpmediaverse' ) ),
		array( 'shield', __( 'Protect member work', 'wpmediaverse' ), __( 'Add a watermark on its own, and check uploads with the AI service you prefer.', 'wpmediaverse' ) ),
	),
	'groups' => array(
		array(
			__( 'Media and layouts', 'wpmediaverse' ),
			array(
				array( __( 'Photo, video and audio uploads', 'wpmediaverse' ), __( 'Drag and drop, with duplicate and location checks.', 'wpmediaverse' ), true ),
				array( __( 'Albums and collections', 'wpmediaverse' ), __( 'Members keep their work in order.', 'wpmediaverse' ), true ),
				array( __( 'Grid, rows and list layouts', 'wpmediaverse' ), __( 'Clean pages that work on any theme.', 'wpmediaverse' ), true ),
				array( __( 'Instagram, Pinterest, Flickr and Dribbble layouts', 'wpmediaverse' ), __( 'Pick the style that suits your members.', 'wpmediaverse' ), false ),
				array( __( 'Stories', 'wpmediaverse' ), __( 'Short posts that disappear, with seen-by.', 'wpmediaverse' ), false ),
				array( __( 'Watermarks', 'wpmediaverse' ), __( 'Text or logo, placed where you want it.', 'wpmediaverse' ), false ),
				array( __( 'Captions and resume playback', 'wpmediaverse' ), __( 'Watch without sound, and carry on later.', 'wpmediaverse' ), false ),
			),
		),
		array(
			__( 'Social', 'wpmediaverse' ),
			array(
				array( __( 'Reactions, comments, favorites and follows', 'wpmediaverse' ), __( 'Members respond to the work they like.', 'wpmediaverse' ), true ),
				array( __( 'Direct and voice messages', 'wpmediaverse' ), __( 'Private chat with no outside service.', 'wpmediaverse' ), true ),
				array( __( 'Photo challenges, battles and tournaments', 'wpmediaverse' ), __( 'A reason to upload again this week.', 'wpmediaverse' ), false ),
				array( __( 'Upload streaks and boosts', 'wpmediaverse' ), __( 'Reward members who keep going.', 'wpmediaverse' ), false ),
			),
		),
		array(
			__( 'Documents and storage', 'wpmediaverse' ),
			array(
				array( __( 'Storage on your own server', 'wpmediaverse' ), __( 'Works from the first minute.', 'wpmediaverse' ), true ),
				array( __( 'Document folders and sharing', 'wpmediaverse' ), __( 'Share with one person or a group.', 'wpmediaverse' ), false ),
				array( __( 'Search inside documents', 'wpmediaverse' ), __( 'Find a file by what it says.', 'wpmediaverse' ), false ),
				array( __( 'Cloud storage', 'wpmediaverse' ), __( 'Four services, and you can move back.', 'wpmediaverse' ), false ),
			),
		),
		array(
			__( 'Safety and tools', 'wpmediaverse' ),
			array(
				array( __( 'Privacy for every upload', 'wpmediaverse' ), __( 'Public, members, friends or only me.', 'wpmediaverse' ), true ),
				array( __( 'AI moderation with OpenAI', 'wpmediaverse' ), __( 'Uploads are checked before others see them.', 'wpmediaverse' ), true ),
				array( __( 'Google, AWS and Claude moderation', 'wpmediaverse' ), __( 'Use the AI service you already pay for.', 'wpmediaverse' ), false ),
				array( __( 'Analytics', 'wpmediaverse' ), __( 'See what works, for the site and each item.', 'wpmediaverse' ), false ),
				array( __( 'Import from rtMedia, MediaPress and BuddyBoss', 'wpmediaverse' ), __( 'Move over without losing anything.', 'wpmediaverse' ), false ),
			),
		),
	),
);
