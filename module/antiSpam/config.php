<?php
/**
 * Config schema for the antiSpam module (namespace: modules.antiSpam.*).
 * Read via $this->getModuleConfig('KEY'). Folds into the "Moderation" editor group.
 */

require_once __DIR__ . '/../../configs/_fieldTypes.php';

use function Kokonotsuba\config\fields\{boolField, intField};

return [
	'_group'  => 'Moderation',
	'_module' => 'Anti-spam',

	'FILTER_BAN_TIME' => intField('config_label_modules.antiSpam.FILTER_BAN_TIME', 24, 'config_desc_modules.antiSpam.FILTER_BAN_TIME'),

	// hit records are pruned past this age; 0 keeps them all. One table serves every board, so site-wide
	'HIT_RETENTION_DAYS' => intField('config_label_modules.antiSpam.HIT_RETENTION_DAYS', 30, 'config_desc_modules.antiSpam.HIT_RETENTION_DAYS', 0, true),

	// menu entries this module adds, see widgetMenuPolicy
	'PostMenu.filterPost' => boolField('config_label_modules.antiSpam.PostMenu.filterPost', true),
];
