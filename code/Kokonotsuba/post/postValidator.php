<?php

namespace Kokonotsuba\post;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\ip\IPValidator;
use Kokonotsuba\post\attachment\fileService;
use Kokonotsuba\request\request;
use Kokonotsuba\thread\threadRepository;
use Kokonotsuba\thread\threadService;
use Kokonotsuba\userRole;

use function Kokonotsuba\libraries\_T;

class postValidator {
	public function __construct(
		private readonly array $config,
		private readonly IPValidator $IPValidator,
		private readonly threadRepository $threadRepository,
		private readonly threadService $threadService,
		private readonly fileService $fileService,
		private readonly request $request,
	) {}
	
	public function registValidate(): void {
		// Ensure required server keys exist before accessing them
		$httpReferer = $this->request->getReferer();	// May be null if header is missing
		$userAgent = $this->request->getUserAgent();	// May be null if header is missing
		$requestMethod = $this->request->isPost() ? 'POST' : ($this->request->getServer('REQUEST_METHOD') ?? null);	// May be null in unusual environments

		// Validate referer and user agent; block common CLI tools and missing headers
		// If referer or user agent is missing OR user agent looks like curl/wget → treat as bot
		if(!$httpReferer || !$userAgent || preg_match("/^(curl|wget)/i", $userAgent)) {
			throw new BoardException('You look like a robot.');
		}

		// Validate the request method; must be POST
		// If the method is missing or not POST → error out
		if($requestMethod != 'POST') {
			throw new BoardException(_T('regist_notpost')); // Informal POST method
		}
	}

	public function validateForDatabase(&$pwdc, &$md5chksum, &$dest, $roleLevel){
		// Continuous submission / same additional image check
		$pwdc = substr(md5($pwdc), 2, 12); // Cookies Password
		if ($roleLevel->isLessThan(userRole::LEV_MODERATOR))  {
			if($dest && $this->config['PREVENT_DUPLICATE_FILE_UPLOADS']) { 
				if($this->fileService->isDuplicateAttachment($md5chksum, true, $this->config['DUPLICATE_FILE_TIME'])){
					throw new BoardException(_T('regist_duplicatefile')); 
				}
			} // Same additional image file check
		}
	}
	
	public function threadSanityCheck(&$postOpRoot, &$flgh, &$thread_uid, &$resno, &$threadDeleted, &$thread) {
		if(
			(
				$resno && ($threadDeleted || empty($thread))
			)
		) {
			// Update the data source in advance, and this new addition is not recorded
			throw new BoardException(_T('regist_threaddeleted'), 404);
		} 
		
		// Determine whether the article you want to respond to has just been deleted
		if($thread_uid){
			if(!$threadDeleted) { // If the thread of the discussion you want to reply to exists
				// Check that the thread is set to suppress response (by the way, take out the post time of the original post)
				$post = $this->threadRepository->getPostsFromThread($thread_uid, false, 0, 0)[0]; // [Special] Take a single article content, but the $post of the return also relies on [$i] to switch articles!

				[$postOpStatus, $postOpRoot] = array($post->getFlags(), $post->getRoot());
				$flgh = new FlagHelper($postOpStatus);
			} else {
				throw new BoardException(_T('thread_not_found'), 404); // Does not exist
			}
		}
		return[$postOpRoot];
	}

	/**
	 * Refuse a post with neither a comment nor a usable file. Text cleanup is postTextCleaner's.
	 *
	 * @param string $com   Comment as typed.
	 * @param array  $files File metadata from the upload step.
	 * @return void
	 * @throws BoardException When there is nothing to post.
	 */
	public function assertCommentOrFile(string $com, array $files): void {
		// get file statuses from your $fileMeta['files'] list
		$fileStatuses = array_column($files, 'status');

		// true if no files were uploaded AT ALL
		$noFilesUploaded = empty($fileStatuses);

		// true if every file has UPLOAD_ERR_NO_FILE
		$allFilesEmpty = (
			!$noFilesUploaded &&
			count(array_unique($fileStatuses)) === 1 &&
			reset($fileStatuses) === UPLOAD_ERR_NO_FILE
		);

		// If there is no comment AND no usable files → reject
		if (!$com && ($noFilesUploaded || $allFilesEmpty)) {
			throw new BoardException(
				$this->config['TEXTBOARD_ONLY']
					? 'ERROR: No text entered.'
					: _T('regist_withoutcomment')
			);
		}
	}

	public function pruneOld(?array $threadUidList): void {
		// Delete old threads
		if(!empty($threadUidList)) {
			$this->threadService->pruneByAmount($threadUidList, $this->config['MAX_THREAD_AMOUNT']);
		}

		// Additional image file capacity limit function is enabled: delete oversized files
		/*if($this->config['STORAGE_LIMIT'] && $this->config['STORAGE_MAX'] > 0){
			$totalAttachmentStorage = $this->board->getTotalAttachmentSpace(); // Get the current size of additional images
			
			if($totalAttachmentStorage > $this->config['STORAGE_MAX']){
				$this->fileService->pruneExcessAttachments(
					$this->board, 
					$totalAttachmentStorage, 
					$this->config['STORAGE_MAX'], 
					false
				);
			}
		}
		*
		* Dev note: this can be re-implemented at a later date if needed	
		*/
	}


		
}
