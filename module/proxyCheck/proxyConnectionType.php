<?php

namespace Kokonotsuba\Modules\proxyCheck;

/** How a post reached the board, as stored in proxy_checks.connection_type. */
enum proxyConnectionType: int {
	/** The lists were not loaded when the post was made, or the address did not parse. */
	case UNKNOWN = 0;
	case BARE = 1;
	/** A commercial VPN or a datacenter/hosting range. */
	case VPN = 2;
	case TOR = 3;

	/** Class suffix the stylesheet colours the icon by. */
	public function cssName(): string {
		return strtolower($this->name);
	}

	/**
	 * The icon's shapes on a 24px grid, drawn as strokes in currentColor like the thread
	 * watcher's star, so the theme's colour tokens decide how it looks. Empty for the types
	 * moduleMain draws otherwise: Tor as the onion image, unknown as a "?".
	 */
	public function iconShapes(): string {
		return match ($this) {
			self::TOR => '',
			// shield with a padlock
			self::VPN => '<path d="M12 2.8 4.5 5.6v5.6c0 4.6 3.1 8.4 7.5 10 4.4-1.6 7.5-5.4 7.5-10V5.6z"/>'
				. '<rect x="9" y="11" width="6" height="5" rx="1"/>'
				. '<path d="M10 11V9.5a2 2 0 0 1 4 0V11"/>',
			// globe
			self::BARE => '<circle cx="12" cy="12" r="9"/>'
				. '<ellipse cx="12" cy="12" rx="4" ry="9"/>'
				. '<path d="M3 12h18M4.5 7.5h15M4.5 16.5h15"/>',
			self::UNKNOWN => '',
		};
	}

	/** Language key of the icon's title. */
	public function labelKey(): string {
		return 'proxy_check_' . strtolower($this->name);
	}
}
