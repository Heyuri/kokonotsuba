<?php
/**
 * Config schema for the proxyCheck module (namespace: modules.proxyCheck.*).
 * Read via $this->getModuleConfig('KEY'). Folds into the "Moderation" editor group.
 *
 * Site-wide: the lists are downloaded once into global/proxy-lists/ and shared by every board.
 * Whether a board checks its posts at all is its ModuleList.proxyCheck switch.
 */

require_once __DIR__ . '/../../configs/_fieldTypes.php';

use function Kokonotsuba\config\fields\{intField, textField};

return [
	'_group'  => 'Moderation',
	'_module' => 'Proxy check',

	// the bulk list only has IPv4 exits; Onionoo adds the IPv6 addresses of exit relays
	'TOR_LIST_URLS' => textField('config_label_modules.proxyCheck.TOR_LIST_URLS',
		"https://check.torproject.org/torbulkexitlist\nhttps://onionoo.torproject.org/details?search=flag:exit&running=true&fields=or_addresses,exit_addresses",
		'config_desc_modules.proxyCheck.TOR_LIST_URLS', global: true),
	'VPN_LIST_URLS' => textField('config_label_modules.proxyCheck.VPN_LIST_URLS',
		"https://raw.githubusercontent.com/X4BNet/lists_vpn/main/output/vpn/ipv4.txt\nhttps://raw.githubusercontent.com/X4BNet/lists_vpn/main/output/datacenter/ipv4.txt",
		'config_desc_modules.proxyCheck.VPN_LIST_URLS', global: true),
	'REFRESH_HOURS' => intField('config_label_modules.proxyCheck.REFRESH_HOURS', 6, 'config_desc_modules.proxyCheck.REFRESH_HOURS', min: 1, global: true),
];
