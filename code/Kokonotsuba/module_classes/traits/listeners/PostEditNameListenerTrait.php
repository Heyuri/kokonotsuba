<?php

namespace Kokonotsuba\module_classes\traits\listeners;

trait PostEditNameListenerTrait {
	/**
	 * Listen for a post's name being edited. The listener is handed the same keys RegistBegin
	 * hands for the name (name, tripcode_input, secure_tripcode_input, capcode, capcode_input,
	 * roleLevel) and sets tripcode / secure_tripcode, which start empty.
	 *
	 * @param string $methodName Method called with (array &$nameInfo).
	 * @param int $priority Higher runs first.
	 * @return void
	 */
	protected function listenPostEditName(string $methodName, int $priority = 0): void {
		$this->moduleContext->moduleEngine->addListener('PostEditName',
			function(array &$nameInfo) use ($methodName) {
				$this->$methodName($nameInfo);
			},
			$priority
		);
	}
}
