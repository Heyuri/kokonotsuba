<?php

namespace Kokonotsuba\routers\routes;

use Kokonotsuba\routers\route;
use Kokonotsuba\action_log\actionType;
use Kokonotsuba\action_log\actionLoggerService;
use Kokonotsuba\cookie\cookieService;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\error\softErrorHandler;
use Kokonotsuba\policy\postPolicy;
use Kokonotsuba\post\deletion\deletedPostsService;
use Kokonotsuba\post\Post;
use Kokonotsuba\post\postService;
use Kokonotsuba\request\request;

use function Kokonotsuba\libraries\getAttachmentsFromPosts;
use function Kokonotsuba\libraries\searchBoardArrayForBoard;
use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\rebuildBoardsFromPosts;
use function Puchiko\request\redirect;

class usrdelRoute implements route {
	/** Posts one request may select: each costs a bcrypt check. */
	private const MAX_POSTS_PER_REQUEST = 20;

	public function __construct(
		private readonly array $config,
		private readonly actionLoggerService $actionLoggerService,
		private readonly postService $postService,
		private readonly deletedPostsService $deletedPostsService,
		private readonly softErrorHandler $softErrorHandler,
		private readonly cookieService $cookieService,
		private postPolicy $postPolicy,
		private ?int $currentUserId,
		private readonly request $request
	) {}

	/* User post deletion */
	public function handle(): void {
		// the password entered by the user for deleting the posts
		$password = $this->request->getParameter('pwd', 'POST', '');

		// the post password from the cookie value
		$passwordFromCookie = $this->cookieService->get('pwdc', '');

		// whether to only delete the attachment of posts
		$onlyImgDel = $this->request->getParameter('onlyimgdel', 'POST', '');

		// IDs of posts to be deleted
		$postUidsForDeletion = $this->collectPostUidsForDeletion();

		// make sure all post uids slated for deletion are integers, each once
		$postUidsForDeletion = array_values(array_unique(array_map('intval', $postUidsForDeletion)));

		// refuse an oversized selection before any post is loaded or hash checked
		$this->assertSelectionWithinLimit($postUidsForDeletion);

		// the account ID, for post deletion-related meta data for staff deletions
		// users will just have a null ID
		$accountId = $this->currentUserId;

		// if the password supplied is empty - then use the password stored in the cookie
		if (empty($password) && $passwordFromCookie !== '') {
			$password = $passwordFromCookie;
		}
		
		// at least 1 post was successfully authenticated for deletion
		$postWasDeleted = false;
		
		// IDs of posts that the user is authorized to delete
		$authenticatedDeletedPostUids = [];

		// post data from posts that were marked for deletion
		$authenticatedPostData = [];

		// no post uids were found (no post checkboxes were selected) - throw an error
		if (!count($postUidsForDeletion)) {
			throw new BoardException(_T('del_notchecked'));
		}

		// get post data for posts that were checked
		$posts = $this->postService->getPostsByUids($postUidsForDeletion);

		// throw an exception if posts is falsey.
		// in this case its likely already been deleted or doesn't exist
		if(!$posts) {
			throw new BoardException(_T('del_wrongpwornotfound'));
		}

		// Call the method to authenticate the posts and log actions
		$this->authenticateAndLogPostDeletions(
			$posts, 
			$password, 
			$onlyImgDel, 
			$postWasDeleted, 
			$authenticatedDeletedPostUids, 
			$authenticatedPostData
		);

		// handle logic directly related to deletion
		$this->handlePostDeletion(
			$postWasDeleted, 
			$onlyImgDel, 
			$authenticatedPostData, 
			$authenticatedDeletedPostUids, 
			$accountId
		);

		// Rebuild the static HTML pages for the board
		rebuildBoardsFromPosts($authenticatedDeletedPostUids, $this->postService);

		// handle page redirecting
		$this->handleDeleteRedirect();
	}

	private function collectPostUidsForDeletion(): array {
		// Initialize an array to store the UIDs marked for deletion
		$postUidsForDeletion = [];

		// Loop through each element in the POST data
		foreach ($this->request->allPost() as $key => $val) {
			// Check if the current value is equal to 'delete'
			if ($val === 'delete') {
				// If the value is 'delete', add the key (UID) to the $postUidsForDeletion array
				$postUidsForDeletion[] = $key;
			}
		}

		// Return the array of UIDs marked for deletion
		return $postUidsForDeletion;
	}

	/**
	 * Refuse a request selecting more posts than one request may check.
	 *
	 * @param int[] $postUids Selected post uids.
	 * @return void
	 * @throws BoardException When too many are selected.
	 */
	private function assertSelectionWithinLimit(array $postUids): void {
		if (count($postUids) > self::MAX_POSTS_PER_REQUEST) {
			throw new BoardException(_T('del_too_many_selected', self::MAX_POSTS_PER_REQUEST), 413);
		}
	}

	private function validatePostRestoreLimit(Post $post): void {
		// staff are not subject to this restriction
		if ($this->postPolicy->canStaffDelete()) {
			return;
		}

		// if the post has been restored by staff at least once, non-staff cannot delete it again
		if ($this->deletedPostsService->hasBeenRestored((int)$post->getUid())) {
			throw new BoardException(_T('del_restored_locked'));
		}
	}

	private function validatePostDeletionTimeLimit(Post $post): void {
		// deletion time limit in hours
		$deletionTimeLimit = intval($this->config['POST_DELETION_TIME_LIMIT'] ?? 168); // default to 168 hours (7 days) if not set

		// extract unix timestamp
		$postTime = strtotime($post->getRoot());

		// convert to seconds - since the time limit is in hours
		$deletionTimeLimit *= 3600;

		// if the post is older than the cutoff limit, then it cannot be deleted by users (only staff can delete old posts)
		if(time() - $postTime > $deletionTimeLimit && !$this->postPolicy->canStaffDelete()) {
			throw new BoardException(_T('del_timeexceeded'));
		}
	}

	private function authenticateAndLogPostDeletions(
		array $posts, 
		string $password, 
		bool $onlyImgDel, 
		bool &$postWasDeleted, 
		array &$authenticatedDeletedPostUids, 
		array &$authenticatedPostData
	): void {

		// every password first, stopping at the first miss: nothing about a post is revealed
		// to someone who cannot delete it, and a wrong password costs one hash check
		$this->assertCanDeleteAll($posts, $password);

		// only now the per-post rules, for posts the visitor has proven are theirs
		foreach ($posts as $post) {
			$this->validatePostDeletionTimeLimit($post);

			$this->validatePostRestoreLimit($post);
		}

		// all checks passed
		$postWasDeleted = count($posts) > 0;

		// collect and log each post
		foreach ($posts as $post) {
			$this->recordAuthenticatedPost($post, $onlyImgDel, $authenticatedDeletedPostUids, $authenticatedPostData);
		}
	}

	/**
	 * Throw the generic wrong-password error unless the password opens every selected post.
	 *
	 * @param Post[] $posts Selected posts.
	 * @param string $password Supplied password.
	 * @return void
	 * @throws BoardException On the first post it does not open.
	 */
	private function assertCanDeleteAll(array $posts, string $password): void {
		foreach ($posts as $post) {
			// staff pass without a hash check
			if (!$this->postPolicy->canDeletePost($post->getPassword() ?? '', $password)) {
				throw new BoardException(_T('del_wrongpwornotfound'));
			}
		}
	}

	/**
	 * Add one authenticated post to the deletion lists and log it.
	 *
	 * @param Post $post Post to delete.
	 * @param bool $onlyImgDel Whether only its files go.
	 * @param int[] &$authenticatedDeletedPostUids Uids to delete.
	 * @param Post[] &$authenticatedPostData Posts to delete.
	 * @return void
	 */
	private function recordAuthenticatedPost(Post $post, bool $onlyImgDel, array &$authenticatedDeletedPostUids, array &$authenticatedPostData): void {
		// the post itself, for attachment deletion
		$authenticatedPostData[] = $post;

		// its uid, for deleting the post
		$authenticatedDeletedPostUids[] = (int)$post->getUid();

		// the board it is on
		$board = searchBoardArrayForBoard($post->getBoardUID());

		// log the file-only or whole-post deletion
		$this->actionLoggerService->logAction(
			"Deleted post No." . $post->getNumber() . ($onlyImgDel ? ' (file only)' : ''),
			$board->getBoardUID(),
			$onlyImgDel ? actionType::POST_FILE_DELETE : actionType::POST_DELETE
		);
	}
	
	private function handlePostDeletion(
		bool $postWasDeleted, 
		bool $deleteAttachment, 
		array $postData, 
		array $postUids, 
		?int $accountId
	): void {
		// if any of the selected posts were authenticated, then delete the posts that were authenticated - unauthenticated posts will not get deleted and just be ignored
		if ($postWasDeleted) {
			// only delete the attachments for posts that have an attachment
			if ($deleteAttachment && $postData) {
				// get all the attachments (if they exist)
				$attachments = getAttachmentsFromPosts($postData);

				// only mark attachments as deleted
				$this->deletedPostsService->deleteFilesFromPosts($attachments, $accountId);
			} 
			
			// delete the posts
			else {
				// run post deletion service method
				$this->postService->removePosts($postUids, $accountId);
			}

		} 

		// No posts were authenticated - throw error
		else {
			$this->softErrorHandler->errorAndExit(_T('del_wrongpwornotfound'));
		}
	}

	private function handleDeleteRedirect(): void {
		// Check if the 'func' key exists in the POST data and if its value is 'delete'
		if ($this->request->getParameter('func', 'POST') === 'delete') {
			// Check if the 'HTTP_REFERER' header is present, which indicates the page the request came from
			$referer = $this->request->getReferer();
			if ($referer !== '') {
				// Send a 302 HTTP response, indicating a temporary redirect
				header('HTTP/1.1 302 Moved Temporarily');
			
				// Redirect the user to the page they came from (using the referer)
				header('Location: ' . $referer);
				exit; // It's a good idea to call exit after header redirects
			}
		} else {
			// If the 'func' key is not 'delete', redirect to the default live index page
			redirect($this->config['LIVE_INDEX_FILE']);
		}
	}


}

