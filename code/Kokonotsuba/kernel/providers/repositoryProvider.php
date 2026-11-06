<?php

namespace Kokonotsuba\kernel\providers;

use Kokonotsuba\account\accountRepository;
use Kokonotsuba\account\accountService;
use Kokonotsuba\action_log\actionLoggerRepository;
use Kokonotsuba\action_log\actionLoggerService;
use Kokonotsuba\ban\banAppealRepository;
use Kokonotsuba\ban\banRepository;
use Kokonotsuba\ban\banService;
use Kokonotsuba\ban\visitorTokenSigner;
use Kokonotsuba\capcode_backend\capcodeRepository;
use Kokonotsuba\capcode_backend\capcodeService;
use Kokonotsuba\containers\appContainer;
use Kokonotsuba\cookie\cookieDomain;
use Kokonotsuba\log_in\loginAttemptRepository;
use Kokonotsuba\post\attachment\fileRepository;
use Kokonotsuba\post\attachment\fileService;
use Kokonotsuba\post\deletion\deletedPostsRepository;
use Kokonotsuba\post\deletion\deletedPostsService;
use Kokonotsuba\post\deletion\postDeletionService;
use Kokonotsuba\post\postRepository;
use Kokonotsuba\post\postSearchRepository;
use Kokonotsuba\post\postSearchService;
use Kokonotsuba\post\postService;
use Kokonotsuba\quote_link\quoteLinkRepository;
use Kokonotsuba\quote_link\quoteLinkService;
use Kokonotsuba\quote_link\textQuoteRepository;
use Kokonotsuba\quote_link\textQuoteResolver;
use Kokonotsuba\thread\postRedirectRepository;
use Kokonotsuba\thread\postRedirectService;
use Kokonotsuba\thread\threadExtrasService;
use Kokonotsuba\thread\threadRepository;
use Kokonotsuba\thread\threadService;

/** Accounts, the action log, bans and the post/thread repositories and services. */
final class repositoryProvider {
	public static function register(appContainer $container): void {
		$databaseConnection = $container->get('databaseConnection');
		$transactionManager = $container->get('transactionManager');
		$tableNames = $container->get('tableNames');
		$request = $container->get('request');
		$cookieService = $container->get('cookieService');
		$globalConfig = $container->get('globalConfig');

		$accountRepository = new accountRepository($databaseConnection, $tableNames['ACCOUNT_TABLE']);
		$loginAttemptRepository = new loginAttemptRepository($databaseConnection, $tableNames['LOGIN_ATTEMPT_TABLE']);

		$actionLoggerRepository = new actionLoggerRepository($databaseConnection, $tableNames['ACTIONLOG_TABLE'], $tableNames['BOARD_TABLE']);
		$actionLoggerService = new actionLoggerService($actionLoggerRepository, $accountRepository, $request, $transactionManager); 

		$accountService = new accountService($accountRepository, $actionLoggerService, $request);

		// ───────────────────────────────────────
		// Ban Bootstrap
		// ───────────────────────────────────────
		$banRepository = new banRepository($databaseConnection, $tableNames['BAN_TABLE'], $tableNames['BAN_APPEAL_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['POST_TABLE'], $tableNames['BOARD_TABLE']);
		$banAppealRepository = new banAppealRepository($databaseConnection, $tableNames['BAN_APPEAL_TABLE'], $tableNames['BAN_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['BOARD_TABLE']);

		// Key for the visitor token's signature. Its own setting when the install has one, otherwise the
		// secrets every install already has - install.php generates both, and the signer derives its own
		// key from whatever it is handed rather than using it raw.
		$visitorTokenSecret = (string) ($globalConfig['VISITOR_TOKEN_SECRET'] ?? '');

		if ($visitorTokenSecret === '') {
			$visitorTokenSecret = (string) ($globalConfig['TRIPSALT'] ?? '') . (string) ($globalConfig['IDSEED'] ?? '');
		}

		$banService = new banService(
			$banRepository,
			$banAppealRepository,
			$request,
			$cookieService,
			(string) ($globalConfig['VISITOR_TOKEN_COOKIE'] ?? 'koko'),
			(int) ($globalConfig['VISITOR_TOKEN_DAYS'] ?? 730),
			new visitorTokenSigner($visitorTokenSecret),
			$actionLoggerService,
			$transactionManager,
			cookieDomain::shared(
				(string) ($globalConfig['VISITOR_TOKEN_DOMAIN'] ?? ''),
				(string) ($globalConfig['WEBSITE_URL'] ?? ''),
				$request->getHttpHost()
			)
		);

		// Hand every visitor a token if they haven't got one. Costs a cookie header and nothing else:
		// nothing is written server-side, and a ban tied to a browser is matched against the cookie
		// itself, so it follows that browser to any address without anything having to track it.
		$banService->issueVisitorToken();

		// ───────────────────────────────────────
		// Post/Thread Bootstrap
		// ───────────────────────────────────────
		$fileRepository = new fileRepository($databaseConnection, $tableNames['FILE_TABLE'], $tableNames['POST_TABLE'], $tableNames['DELETED_POSTS_TABLE']);
		$fileService = new fileService($fileRepository);
		$threadRepository = new threadRepository($databaseConnection, $tableNames['POST_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['THREAD_THEMES_TABLE'], $tableNames['DELETED_POSTS_TABLE'], $tableNames['FILE_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['SOUDANE_TABLE'], $tableNames['NOTE_TABLE'], $tableNames['COUNTRY_FLAG_TABLE'], $tableNames['DISPLAY_IP_TABLE'], $tableNames['REPORT_TABLE']);
		$postRepository = new postRepository($databaseConnection, $tableNames['POST_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['DELETED_POSTS_TABLE'], $tableNames['FILE_TABLE'], $tableNames['SOUDANE_TABLE'], $tableNames['NOTE_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['COUNTRY_FLAG_TABLE'], $tableNames['DISPLAY_IP_TABLE'], $tableNames['REPORT_TABLE'], $tableNames['BOARD_TABLE']);
		$deletedPostsRepository = new deletedPostsRepository($databaseConnection, $tableNames['DELETED_POSTS_TABLE'], $tableNames['POST_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['FILE_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['SOUDANE_TABLE'], $tableNames['NOTE_TABLE'], $tableNames['BOARD_TABLE']);
		$deletedPostsService = new deletedPostsService($transactionManager, $deletedPostsRepository, $fileService, $actionLoggerService, $postRepository, $threadRepository);
		$postDeletionService = new postDeletionService($postRepository, $transactionManager, $threadRepository, $deletedPostsService, $request);
		$postService = new postService($postRepository, $transactionManager, $threadRepository, $deletedPostsService, $request, $postDeletionService);
		$threadExtrasService = new threadExtrasService($databaseConnection, $tableNames['SOUDANE_TABLE'], $tableNames['COUNTRY_FLAG_TABLE'], $tableNames['DISPLAY_IP_TABLE'], $tableNames['NOTE_TABLE'], $tableNames['THREAD_THEMES_TABLE'], $tableNames['PROXY_CHECK_TABLE']);
		$threadService = new threadService($threadRepository, $postRepository, $postService, $transactionManager, $deletedPostsService, $fileService, $threadExtrasService);
		$quoteLinkRepository = new quoteLinkRepository($databaseConnection, $tableNames['QUOTE_LINK_TABLE'], $tableNames['POST_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['DELETED_POSTS_TABLE']);
		$quoteLinkService = new quoteLinkService($quoteLinkRepository, $postRepository);
		$textQuoteResolver = new textQuoteResolver(new textQuoteRepository($databaseConnection, $tableNames['POST_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['DELETED_POSTS_TABLE'], $tableNames['FILE_TABLE']));
		$postSearchRepository = new postSearchRepository($databaseConnection, $tableNames['POST_TABLE'], $tableNames['THREAD_TABLE'], $tableNames['DELETED_POSTS_TABLE'], $tableNames['FILE_TABLE'], $tableNames['SOUDANE_TABLE'], $tableNames['NOTE_TABLE'], $tableNames['ACCOUNT_TABLE'], $tableNames['COUNTRY_FLAG_TABLE'], $tableNames['DISPLAY_IP_TABLE']);
		$postSearchService = new postSearchService($postSearchRepository);
		$postRedirectRepository = new postRedirectRepository($databaseConnection, $tableNames['THREAD_REDIRECT_TABLE'], $tableNames['THREAD_TABLE']);
		$postRedirectService = new postRedirectService($postRedirectRepository, $threadService);
		$capcodeRepository = new capcodeRepository($databaseConnection, $tableNames['CAPCODE_TABLE'], $tableNames['ACCOUNT_TABLE']);
		$capcodeService = new capcodeService($capcodeRepository, $transactionManager);

		// ───────────────────────────────────────
		// Register in container
		// ───────────────────────────────────────
		$container->set('accountRepository', $accountRepository);
		$container->set('loginAttemptRepository', $loginAttemptRepository);
		$container->set('actionLoggerRepository', $actionLoggerRepository);
		$container->set('actionLoggerService', $actionLoggerService);
		$container->set('accountService', $accountService);
		$container->set('banRepository', $banRepository);
		$container->set('banAppealRepository', $banAppealRepository);
		$container->set('banService', $banService);
		$container->set('fileRepository', $fileRepository);
		$container->set('fileService', $fileService);
		$container->set('threadRepository', $threadRepository);
		$container->set('postRepository', $postRepository);
		$container->set('deletedPostsRepository', $deletedPostsRepository);
		$container->set('deletedPostsService', $deletedPostsService);
		$container->set('postDeletionService', $postDeletionService);
		$container->set('postService', $postService);
		$container->set('threadService', $threadService);
		$container->set('quoteLinkRepository', $quoteLinkRepository);
		$container->set('quoteLinkService', $quoteLinkService);
		$container->set('textQuoteResolver', $textQuoteResolver);
		$container->set('postSearchRepository', $postSearchRepository);
		$container->set('postSearchService', $postSearchService);
		$container->set('postRedirectRepository', $postRedirectRepository);
		$container->set('postRedirectService', $postRedirectService);
		$container->set('capcodeRepository', $capcodeRepository);
		$container->set('capcodeService', $capcodeService);
	}
}
