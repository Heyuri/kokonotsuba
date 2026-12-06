<?php
/**
 * Page layout, templates and pagination (core). Module display settings (thread list, search,
 * index truncator, additional info, ...) are declared by their own module and fold into this group.
 */

require_once __DIR__ . '/_fieldTypes.php';

use function Kokonotsuba\config\fields\{boolField, intField, stringField, textField, templateField};

// The front page URL's default is the site-wide one from global/siteSettings.php, falling back to
// the backend directory (globalconfig.php).
$homeDefault = getGlobalConfig()['HOME'] ?? '';

return [
	'_group' => 'Appearance & pagination',

	'HOME'               => stringField('config_label_HOME', $homeDefault, 'config_desc_HOME', global: true),
	'FOOTTEXT'           => textField('config_label_FOOTTEXT', '', 'config_desc_FOOTTEXT'),
	'REF_URL'            => stringField('config_label_REF_URL', '', 'config_desc_REF_URL'),
	'CUSTOM_HEAD'        => textField('config_label_CUSTOM_HEAD', '', 'config_desc_CUSTOM_HEAD'),

	'TEMPLATE_FILE'       => templateField('config_label_TEMPLATE_FILE', 'kokoimg', 'config_desc_TEMPLATE_FILE'),
	'REPLY_TEMPLATE_FILE' => templateField('config_label_REPLY_TEMPLATE_FILE', 'kokoimg', 'config_desc_REPLY_TEMPLATE_FILE'),

	'TOP_THREAD_PAGER'   => boolField('config_label_TOP_THREAD_PAGER', false, 'config_desc_TOP_THREAD_PAGER'),
	'RENDER_REPLY_NUMBER'=> boolField('config_label_RENDER_REPLY_NUMBER', true, 'config_desc_RENDER_REPLY_NUMBER'),
	'DELETED_POST_STUBS' => boolField('config_label_DELETED_POST_STUBS', true, 'config_desc_DELETED_POST_STUBS'),
	// Page sizes divide: 0 is not a size but a crash in every pager and quote link.
	'REPLIES_PER_PAGE'   => intField('config_label_REPLIES_PER_PAGE', 200, 'config_desc_REPLIES_PER_PAGE', 1),

	'PAGE_DEF'           => intField('config_label_PAGE_DEF', 15, 'config_desc_PAGE_DEF', 1),
	'ADMIN_PAGE_DEF'     => intField('config_label_ADMIN_PAGE_DEF', 100, 'config_desc_ADMIN_PAGE_DEF', 1),
	'RE_DEF'             => intField('config_label_RE_DEF', 5, 'config_desc_RE_DEF'),
	'STICKY_RE_DEF'      => intField('config_label_STICKY_RE_DEF', 1, 'config_desc_STICKY_RE_DEF'),
	'RE_PAGE_DEF'        => intField('config_label_RE_PAGE_DEF', 1000, 'config_desc_RE_PAGE_DEF'),
	'MAX_RES'            => intField('config_label_MAX_RES', 1000, 'config_desc_MAX_RES'),
	'MAX_THREAD_AMOUNT'  => intField('config_label_MAX_THREAD_AMOUNT', 150, 'config_desc_MAX_THREAD_AMOUNT'),
	'MAX_AGE_TIME'       => intField('config_label_MAX_AGE_TIME', 0, 'config_desc_MAX_AGE_TIME'),

	'STATIC_HTML_UNTIL'  => intField('config_label_STATIC_HTML_UNTIL', 10, 'config_desc_STATIC_HTML_UNTIL', min: -1),
	'GZIP_COMPRESS_LEVEL'=> intField('config_label_GZIP_COMPRESS_LEVEL', 0, 'config_desc_GZIP_COMPRESS_LEVEL', global: true),
	'MINIFY_HTML'        => boolField('config_label_MINIFY_HTML', false, 'config_desc_MINIFY_HTML'),
	'AUTO_LINK'          => boolField('config_label_AUTO_LINK', true, 'config_desc_AUTO_LINK'),
];
