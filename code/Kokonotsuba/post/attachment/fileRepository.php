<?php

namespace Kokonotsuba\post\attachment;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/** Repository for post attachment file records. */
class fileRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $fileTable,
		private readonly string $postTable,
		private readonly string $deletedPostsTable,
	) {
		parent::__construct($databaseConnection, $fileTable);
		self::validateTableNames($postTable, $deletedPostsTable);
	}

	/**
	 * Fetch a single file entry by its primary key ID, with joined post and board data.
	 *
	 * @param int $fileId File row ID.
	 * @return fileEntry|false The hydrated fileEntry, or false if not found.
	 */
	public function getFileById(int $fileId): false|fileEntry {
		// one file by id
		return $this->baseFileQuery()
			->where('f.id', $fileId)
			->firstAs(fileEntry::class);
	}

	/**
	 * Fetch all file entries belonging to the given post UID.
	 *
	 * @param int $postUid Post UID.
	 * @return fileEntry[]|false Array of hydrated fileEntry objects, or false if none found.
	 */
	public function getFilesForPost(int $postUid): false|array {
		// every file of the post
		return $this->baseFileQuery()
			->where('f.post_uid', $postUid)
			->getAs(fileEntry::class);
	}

	/**
	 * Fetch all file entries for posts in the given thread.
	 * Optionally excludes files that are already flagged as deleted in the deletedPosts table.
	 *
	 * @param string $threadUid              Thread UID.
	 * @param bool   $excludeAlreadyDeleted  If true, skip files with an open deletion record.
	 * @return fileEntry[]|false Array of hydrated fileEntry objects, or false if none found.
	 */
	public function getFilesForThread(string $threadUid, bool $excludeAlreadyDeleted = false): false|array {
		// every file of the thread
		$query = $this->baseFileQuery()->where('p.thread_uid', $threadUid);

		// skip files already under an open deletion
		if ($excludeAlreadyDeleted) {
			$query->whereNotExists($this->openFileDeletionSubquery($query));
		}

		return $query->getAs(fileEntry::class);
	}

	/**
	 * Correlated subquery for an open, non-proxy deletion of a reply's file or of the whole reply.
	 *
	 * @param queryBuilder $outer Base file query (aliases f and p).
	 * @return queryBuilder
	 */
	private function openFileDeletionSubquery(queryBuilder $outer): queryBuilder {
		return $outer->sub($this->deletedPostsTable, 'dp1')
			->select(sql::value(1))
			->where('dp1.open_flag', 1)
			->where('dp1.by_proxy', 0)
			->where('p.is_op', 0)
			->whereGroup($this->fileOrWholePostDeleted(...));
	}

	/**
	 * Deletion row covers this file, or the whole post when it names no file.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function fileOrWholePostDeleted(conditionGroup $group): void {
		// this file was deleted
		$group->whereColumn('dp1.file_id', '=', 'f.id');

		// or the whole post was
		$group->orWhereGroup($this->wholePostDeleted(...));
	}

	/**
	 * Deletion row with no file id for this post.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function wholePostDeleted(conditionGroup $group): void {
		// post-level deletion of this post
		$group->whereNull('dp1.file_id')->whereColumn('dp1.post_uid', '=', 'p.post_uid');
	}

	/**
	 * Fetch all file entries for an array of post UIDs.
	 *
	 * @param int[] $postUids Array of post UIDs.
	 * @return fileEntry[]|false Array of hydrated fileEntry objects, or false if none found.
	 */
	public function getAttachmentsFromPostUids(array $postUids): false|array {
		// every file of those posts
		return $this->baseFileQuery()
			->whereIn('f.post_uid', $postUids)
			->getAs(fileEntry::class);
	}

	/**
	 * Shared SELECT/JOIN base for file queries, joining the post and deletedPosts tables.
	 *
	 * @return queryBuilder Base query without conditions.
	 */
	private function baseFileQuery(): queryBuilder {
		return $this->from($this->table, 'f')
			->distinct()
			->select('f.*', 'p.boardUID', 'p.thread_uid')
			->join($this->postTable, 'p', 'p.post_uid', '=', 'f.post_uid')
			->leftJoin($this->deletedPostsTable, 'dp', 'dp.post_uid', '=', 'f.post_uid');
	}

	/**
	 * Delete file rows for the given file IDs.
	 *
	 * @param int[] $fileIds Array of file row IDs to delete.
	 * @return void
	 */
	public function deleteFileRows(array $fileIds): void {
		$this->deleteWhereIn('id', $fileIds);
	}

	/**
	 * Set the is_hidden flag on the given file IDs.
	 *
	 * @param int[]  $fileIds Array of file row IDs to update.
	 * @param bool   $flag    True to hide, false to unhide.
	 * @return void
	 */
	public function setHiddenStatuses(array $fileIds, bool $flag): void {
		$this->updateWhereIn(['is_hidden' => (int) $flag], 'id', $fileIds);
	}

	/**
	 * Insert a new file attachment row.
	 *
	 * @param int         $post_uid            Post UID this file belongs to.
	 * @param string|null $file_name           Original filename.
	 * @param string|null $stored_filename     Server-stored filename.
	 * @param string|null $file_ext            File extension.
	 * @param string|null $file_md5            MD5 hash of the file.
	 * @param int|null    $file_width          Image width in pixels.
	 * @param int|null    $file_height         Image height in pixels.
	 * @param int|null    $thumb_file_width    Thumbnail width in pixels.
	 * @param int|null    $thumb_file_height   Thumbnail height in pixels.
	 * @param int|null    $file_size           File size in bytes.
	 * @param string|null $mime_type           MIME type string.
	 * @param bool        $is_hidden           Whether the file is in purgatory.
	 * @param bool        $is_deleted          Whether the file is marked deleted.
	 * @return int The id the row was given.
	 */
	public function insertFileRow(
		int $post_uid,
		?string $file_name,
		?string $stored_filename,
		?string $file_ext,
		?string $file_md5,
		?int $file_width,
		?int $file_height,
		?int $thumb_file_width,
		?int $thumb_file_height,
		?int $file_size,
		?string $mime_type,
		bool $is_hidden,
		bool $is_deleted = false,
	): int {
		$this->insert([
			'post_uid' => $post_uid,
			'file_name' => $file_name,
			'stored_filename' => $stored_filename,
			'file_ext' => $file_ext,
			'file_md5' => $file_md5,
			'file_width' => $file_width,
			'file_height' => $file_height,
			'thumb_file_width' => $thumb_file_width,
			'thumb_file_height' => $thumb_file_height,
			'file_size' => $file_size,
			'mime_type' => $mime_type,
			'is_hidden' => (int) $is_hidden,
			'is_deleted' => (int) $is_deleted,
		]);

		return (int)$this->lastInsertId();
	}

	/**
	 * Toggle the is_animated flag on the given file row.
	 *
	 * @param int  $fileId  File row ID.
	 * @param bool $animate True to mark as animated, false to unmark.
	 * @return void
	 */
	public function toggleAnimatedFileById(int $fileId, bool $animate): void {
		$this->updateWhere(['is_animated' => (int)$animate], 'id', $fileId);
	}

	/**
	 * Toggle the is_spoilered flag on the given file row.
	 *
	 * @param int  $fileId  File row ID.
	 * @param bool $spoil   True to mark as spoilered, false to unmark.
	 * @return void
	 */
	public function toggleSpoiledFileById(int $fileId, bool $spoil): void {
		$this->updateWhere(['is_spoilered' => (int)$spoil], 'id', $fileId);
	}

	/**
	 * Toggle the is_deleted flag on the given file IDs.
	 *
	 * @param int[]  $fileIDs Array of file row IDs to update.
	 * @param bool   $delete  True to mark deleted, false to restore.
	 * @return void
	 */
	public function toggleIsDeleted(array $fileIDs, bool $delete): void {
		$this->updateWhereIn(['is_deleted' => (int) $delete], 'id', $fileIDs);
	}

	/**
	 * Check whether a file with the given MD5 hash already exists in the table.
	 *
	 * @param string   $md5Hash            MD5 hash to search for.
	 * @param bool     $countDeleted       If false, ignore rows where is_deleted = 1.
	 * @param int|null $timeRangeInSeconds If set, only check for hashes added within the last N seconds.
	 * @return bool True if a matching hash is found.
	 */
    public function checkDuplicateHash(string $md5Hash, bool $countDeleted = true, ?int $timeRangeInSeconds = null): bool {
        // rows with this hash
        $query = $this->from()->where('file_md5', $md5Hash);

        // live files only
        if (!$countDeleted) {
            $query->where('is_deleted', 0);
        }

        // added within the time range
        if ($timeRangeInSeconds !== null) {
            $timeThreshold = time() - $timeRangeInSeconds;
            $query->where('timestamp_added', '>=', sql::fn('FROM_UNIXTIME', sql::value($timeThreshold)));
        }

        return $query->exists();
    }
}