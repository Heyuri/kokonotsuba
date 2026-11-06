<?php
/**
 * Config schema for the antiFlood module. Keys are declared under modules.antiFlood.* and read
 * via $this->getModuleConfig('KEY'). Folds into the "Flooding & rate limits" editor group.
 */

require_once __DIR__ . '/../../configs/_fieldTypes.php';

use function Kokonotsuba\config\fields\intField;

return [
	'_group'  => 'Flooding & rate limits',
	'_module' => 'Anti-flood',

	'POST_COOLDOWN'                   => intField('config_label_modules.antiFlood.POST_COOLDOWN', 5, 'config_desc_modules.antiFlood.POST_COOLDOWN'),
	'FILE_POST_COOLDOWN'              => intField('config_label_modules.antiFlood.FILE_POST_COOLDOWN', 10, 'config_desc_modules.antiFlood.FILE_POST_COOLDOWN'),
	'THREAD_COOLDOWN'                 => intField('config_label_modules.antiFlood.THREAD_COOLDOWN', 60, 'config_desc_modules.antiFlood.THREAD_COOLDOWN'),
	'BOARD_THREAD_COOLDOWN'           => intField('config_label_modules.antiFlood.BOARD_THREAD_COOLDOWN', 30, 'config_desc_modules.antiFlood.BOARD_THREAD_COOLDOWN'),
	'BURST_POSTS'                     => intField('config_label_modules.antiFlood.BURST_POSTS', 10, 'config_desc_modules.antiFlood.BURST_POSTS'),
	'BURST_WINDOW'                    => intField('config_label_modules.antiFlood.BURST_WINDOW', 60, 'config_desc_modules.antiFlood.BURST_WINDOW'),
	'BURST_MUTE_SECONDS'              => intField('config_label_modules.antiFlood.BURST_MUTE_SECONDS', 600, 'config_desc_modules.antiFlood.BURST_MUTE_SECONDS'),
	'SURGE_POSTS_PER_MINUTE'          => intField('config_label_modules.antiFlood.SURGE_POSTS_PER_MINUTE', 0, 'config_desc_modules.antiFlood.SURGE_POSTS_PER_MINUTE'),
	'SURGE_FACTOR'                    => intField('config_label_modules.antiFlood.SURGE_FACTOR', 3, 'config_desc_modules.antiFlood.SURGE_FACTOR', min: 1),
	'SURGE_LOCK_PER_MINUTE'           => intField('config_label_modules.antiFlood.SURGE_LOCK_PER_MINUTE', 0, 'config_desc_modules.antiFlood.SURGE_LOCK_PER_MINUTE'),
	'SURGE_LOCK_MINUTES'              => intField('config_label_modules.antiFlood.SURGE_LOCK_MINUTES', 15, 'config_desc_modules.antiFlood.SURGE_LOCK_MINUTES'),
	'SAME_COMMENT_TIME_WINDOW'        => intField('config_label_modules.antiFlood.SAME_COMMENT_TIME_WINDOW', 10, 'config_desc_modules.antiFlood.SAME_COMMENT_TIME_WINDOW'),
	'SAME_THREAD_COMMENT_TIME_WINDOW' => intField('config_label_modules.antiFlood.SAME_THREAD_COMMENT_TIME_WINDOW', 10, 'config_desc_modules.antiFlood.SAME_THREAD_COMMENT_TIME_WINDOW'),
	'ALLOWED_COMMENT_REPETITIONS'     => intField('config_label_modules.antiFlood.ALLOWED_COMMENT_REPETITIONS', 5, 'config_desc_modules.antiFlood.ALLOWED_COMMENT_REPETITIONS'),
];
