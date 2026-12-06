<?php
/**
 * Config schema for the privateMessage module (namespace: modules.privateMessage.*).
 * Read via $this->getModuleConfig('KEY'). Folds into the "Miscellaneous" editor group.
 */

require_once __DIR__ . '/../../configs/_fieldTypes.php';

use function Kokonotsuba\config\fields\{boolField, intField};

return [
	'_group'  => 'Miscellaneous',
	'_module' => 'Private messages',

	'APPEND_TRIP_PM_BUTTON_TO_POST' => boolField('config_label_modules.privateMessage.APPEND_TRIP_PM_BUTTON_TO_POST', true, 'config_desc_modules.privateMessage.APPEND_TRIP_PM_BUTTON_TO_POST'),

	// PMs are one site-wide store, so the send limit is too
	'SEND_LIMIT' => intField('config_label_modules.privateMessage.SEND_LIMIT', 10, 'config_desc_modules.privateMessage.SEND_LIMIT', min: 0, global: true),
	'SEND_LIMIT_WINDOW' => intField('config_label_modules.privateMessage.SEND_LIMIT_WINDOW', 600, 'config_desc_modules.privateMessage.SEND_LIMIT_WINDOW', min: 1, global: true),
];
