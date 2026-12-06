<?php

namespace Kokonotsuba\module_classes\traits\listeners;

trait RegistGateListenerTrait {
	/**
	 * Listen for the posting gate: the cheap "may this poster post at all" checks (bans, flood,
	 * read-only, lockdown) that run before any upload is read, so a refused poster never makes the
	 * server parse or thumbnail a file. The listener gets one array, by reference, with the keys
	 * ip, isThreadSubmit, roleLevel, thread and hasFile; it refuses by throwing.
	 *
	 * @param string $methodName Method called with (array &$gateInfo).
	 * @param int $priority Higher runs first.
	 * @return void
	 */
	protected function listenRegistGate(string $methodName, int $priority = 0): void {
		$this->moduleContext->moduleEngine->addListener('RegistGate',
			function(array &$gateInfo) use ($methodName) {
				$this->$methodName($gateInfo);
			},
			$priority
		);
	}
}
