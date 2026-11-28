<?php

namespace Kokonotsuba\kernel\providers;

use Kokonotsuba\account\staffAccountFromSession;
use Kokonotsuba\containers\appContainer;
use Kokonotsuba\policy\accountPolicy;
use Kokonotsuba\policy\postPolicy;
use Kokonotsuba\policy\postRenderingPolicy;

/**
 * The session's account and the policies built from its role. A web request registers this
 * only after the session is checked and refreshed, so a changed role takes effect at once.
 */
final class policyProvider {
	public static function register(appContainer $container): void {
		$authLevels = $container->get('globalConfig')['AuthLevels'];

		// the viewer, as the session now stands
		$staffAccountFromSession = new staffAccountFromSession;
		$currentUserId = $staffAccountFromSession->getUID();
		$roleLevel = $staffAccountFromSession->getRoleLevel();

		// policies for posts, post rendering and accounts
		$postPolicy = new postPolicy($authLevels, $roleLevel, $currentUserId);
		$postRenderingPolicy = new postRenderingPolicy($authLevels, $roleLevel, $currentUserId, $container->get('cookieService'));
		$accountPolicy = new accountPolicy($authLevels, $roleLevel, $currentUserId);

		$container->set('staffAccountFromSession', $staffAccountFromSession);
		$container->set('currentUserId', $currentUserId);
		$container->set('postPolicy', $postPolicy);
		$container->set('postRenderingPolicy', $postRenderingPolicy);
		$container->set('accountPolicy', $accountPolicy);
	}
}
