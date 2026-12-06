<?php

namespace Kokonotsuba\libraries;

use Kokonotsuba\post\Post;
use Kokonotsuba\post\deletion\DeletedPost;

/**
 * Build a normalized attachment array from a database row.
 *
 * Extracts attachment-related fields from a flat row (post + attachment fields)
 * and returns them in a structured, consistent format.
 *
 * @param array $row  The database row containing post and attachment columns.
 * @return array       Normalized attachment data.
 */
function buildAttachment(array $row): array {
	return [
		'fileId'         => $row['attachment_id'],
		'fileName'       => $row['attachment_file_name'],
		'storedFileName' => $row['attachment_stored_filename'],
		'fileExtension'  => $row['attachment_file_ext'],
		'fileMd5'        => $row['attachment_file_md5'],
		'fileSize'       => $row['attachment_file_size'],
		'fileWidth'      => $row['attachment_file_width'],
		'fileHeight'     => $row['attachment_file_height'],
		'thumbWidth'     => $row['attachment_thumb_width'],
		'thumbHeight'    => $row['attachment_thumb_height'],
		'mimeType'       => $row['attachment_mime_type'],
		'isHidden'       => $row['attachment_is_hidden'],
		'isAnimated'     => $row['attachment_is_animated'],
		'isSpoilered'    => $row['attachment_is_spoilered'],
		'isDeleted'      => $row['attachment_is_deleted'],
		'onlyFileDeleted' => $row['file_only_deleted'] ?? false,
		'timestampAdded' => $row['attachment_timestamp_added'],
		'postUid'        => $row['post_uid'],
		'boardUID'       => $row['boardUID'],
		'isLegacy'       => false
	];
}

/**
 * Merge multiple SQL rows representing the same post into a single
 * structured post array containing:
 *  - post-level data
 *  - attachments[]
 *  - deleted_attachments[]
 *
 * @param false|array $rows
 * @return false|Post[]
 */
function mergeMultiplePostRows(null|false|array $rows): false|array {
	if (!$rows) {
		return false;
	}

	$posts = [];

	foreach ($rows as $row) {
		$uid = $row['post_uid'];

		// Initialize the Post object if we haven't seen this uid yet
		if (!isset($posts[$uid])) {
			$posts[$uid] = new Post($row);
		}

		// Merge attachment, deletion, and note data from this row
		mergeRowIntoPost($posts[$uid], $row);

		// soudane data
		if (isset($row['votes_total_count']) && $row['votes_total_count'] !== null) {
			$posts[$uid]->setVotes([
				'total_score' => $row['votes_total_count'],
				'yeah_count' => $row['votes_yeah_count'],
				'nope_count' => $row['votes_nope_count']
			]);
		}
	}

	// apply deletion meta data to attachments
	applyDeletionMetadata($posts);

	// Return flat array of merged posts
	return array_values($posts);
}

/**
 * Merge a single $row into a post structure:
 *  - ensures attachments[] exists
 *  - ensures deleted_attachments[] exists
 *  - merges attachment data
 *  - merges deleted-attachment metadata
 *  - strips attachment_* columns
 *
 * @param Post $target The post entry being built
 * @param array $row    The SQL row
 */
function mergeRowIntoPost(Post &$target, array $row): void {
	// normal attachments
	if (!empty($row['attachment_id'])) {
		$target->addAttachment($row['attachment_id'], buildAttachment($row));
	}

	// deleted attachments
	if (!empty($row['file_id'])) {
		$target->addDeletedAttachment($row['file_id'], [
			'deleted_post_id'   => $row['deleted_post_id'] ?? null,
			'deleted_by'        => $row['deleted_by'] ?? null,
			'deleted_at'        => $row['deleted_at'] ?? null,
			'restored_at'       => $row['restored_at'] ?? null,
			'file_only_deleted' => (bool)($row['file_only_deleted'] ?? false),
			'by_proxy'          => (bool)($row['by_proxy'] ?? false),
		]);
	}

	// staff notes
	if (!empty($row['note_id'])) {
		$target->addStaffNote($row['note_id'], [
			'id'                     => $row['note_id'],
			'note_submitted'         => $row['note_submitted'],
			'note_added_by'          => $row['note_added_by'],
			'note_text'              => $row['note_text'],
			'note_added_by_username' => $row['note_added_by_username'],
		]);
	}
}

/**
 * Remove all columns in $cols from a post row.
 *
 * @param array &$row  Row to clean (modified in-place)
 * @param array $cols   Columns to remove
 */
function stripColumns(array &$row, array $cols): void {
	foreach ($cols as $c) {
		unset($row[$c]);
	}
}

function stripAttachmentColumns(array &$row): void {
	stripColumns($row, [
		'attachment_id',
		'attachment_file_name',
		'attachment_stored_filename',
		'attachment_file_ext',
		'attachment_file_md5',
		'attachment_file_size',
		'attachment_file_width',
		'attachment_file_height',
		'attachment_thumb_width',
		'attachment_thumb_height',
		'attachment_mime_type',
		'attachment_is_hidden',
		'attachment_is_animated',
		'attachment_is_spoilered',
		'attachment_is_deleted',
		'attachment_timestamp_added',
	]);
}

function stripSoudaneColumns(array &$row): void {
	stripColumns($row, [
		'votes_total_count',
		'votes_yeah_count',
		'votes_nope_count'
	]);
}

function stripNoteColumns(array &$row): void {
    stripColumns($row, [
        'note_id',
        'note_submitted',
        'note_added_by',
        'note_text'
    ]);
}

function applyDeletionMetadata(array &$posts): void {
	foreach ($posts as $post) {
		$attachments = $post->getAttachments();
		$deletedAttachments = $post->getDeletedAttachments();
		if (!empty($attachments)) {
			foreach ($attachments as $attachmentId => &$att) {
				$att['deletedPostId'] =
					$deletedAttachments[$attachmentId]['deleted_post_id']
					?? null;
			}
			$post->setAttachments($attachments);
		}
	}
}

/**
 * Merge rows for deleted_posts entries into one structure per deleted_post_id.
 *
 * This is used for the deleted-posts (DP) pages where we want one row per
 * deleted_posts.id (dp row), not one row per post_uid.
 *
 * For each dp row:
 *  - the base dp + post columns are kept
 *  - attachments[] is filled (if attachment_id present)
 *  - deleted_attachments[] is filled (if file_id present)
 *
 * @param null|false|array $rows
 * @return false|array
 */
function mergeDeletedPostRows(null|false|array $rows): false|array {
	if (!$rows) {
		return false;
	}

	$entries = [];

	foreach ($rows as $row) {
		// Group by dp.id (aliased as deleted_post_id in your SELECT)
		$dpId = $row['deleted_post_id'] ?? null;

		// Fallback: if for some reason alias missing, group by post_uid
		if ($dpId === null && isset($row['post_uid'])) {
			$dpId = $row['post_uid'];
		}

		if ($dpId === null) {
			continue;
		}

		// Initialize DeletedPost object if we haven't seen this entry yet
		if (!isset($entries[$dpId])) {
			$entries[$dpId] = new DeletedPost($row);
		}

		// Reuse existing logic for wiring up attachments + deleted_attachments
		mergeRowIntoPost($entries[$dpId], $row);

		// soudane data — set the same way mergeMultiplePostRows() does, so a deleted post renders
		// its vote counts like any other post
		if (isset($row['votes_total_count']) && $row['votes_total_count'] !== null) {
			$entries[$dpId]->setVotes([
				'total_score' => $row['votes_total_count'],
				'yeah_count' => $row['votes_yeah_count'],
				'nope_count' => $row['votes_nope_count']
			]);
		}
	}

	return array_values($entries);
}

// sqlLatestDeletionEntry() lived here. It built a derived table of each post's newest deletion
// row so callers could read state off it; use postVisibility::leftJoinOpenDeletion() instead, which gets the same
// answer from uq_open_post without grouping the table.
