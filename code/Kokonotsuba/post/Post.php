<?php

namespace Kokonotsuba\post;

use JsonSerializable;
use Kokonotsuba\userRole;

class Post implements JsonSerializable {
	private array $data;
	private array $attachments = [];
	private array $deletedAttachments = [];
	private array $staffNotes = [];
	private ?array $votes = null;

	private const EXCLUDED_COLUMNS = [
		'attachment_id', 'attachment_file_name', 'attachment_stored_filename',
		'attachment_file_ext', 'attachment_file_md5', 'attachment_file_size',
		'attachment_file_width', 'attachment_file_height', 'attachment_thumb_width',
		'attachment_thumb_height', 'attachment_mime_type', 'attachment_is_hidden',
			'attachment_is_animated', 'attachment_is_spoilered', 'attachment_is_deleted', 'attachment_timestamp_added',
		'votes_total_count', 'votes_yeah_count', 'votes_nope_count',
		'note_id', 'note_submitted', 'note_added_by', 'note_text', 'note_added_by_username',
	];

	/** What a stub keeps: where the post sits, never what it said. */
	private const STUB_COLUMNS = [
		'post_uid', 'no', 'boardUID', 'thread_uid', 'is_op', 'post_position', 'objective_position',
		'post_op_number', 'open_flag', 'file_only_deleted',
	];

	public function __construct(array $data = []) {
		foreach (self::EXCLUDED_COLUMNS as $col) {
			unset($data[$col]);
		}
		$this->data = $data;
	}

	// Core identity
	public function getUid(): int { return (int)($this->data['post_uid'] ?? 0); }
	public function getNumber(): int { return (int)($this->data['no'] ?? 0); }
	public function getBoardUID(): int { return (int)($this->data['boardUID'] ?? 0); }
	public function getThreadUid(): string { return (string)($this->data['thread_uid'] ?? ''); }
	public function isOp(): bool { return (bool)($this->data['is_op'] ?? false); }
	public function getPostPosition(): int { return (int)($this->data['post_position'] ?? 0); }
	/**
	 * The post's true ordinal within its thread (OP = 0), computed from the currently
	 * visible replies. Use this for pagination page math — post_position is a stored
	 * insert counter that drifts after deletions. Falls back to post_position when the
	 * position column wasn't selected (queries that don't include it).
	 */
	public function getObjectivePosition(): int {
		return (int)($this->data['objective_position'] ?? $this->data['post_position'] ?? 0);
	}

	public function setObjectivePosition(int $position): void { $this->data['objective_position'] = $position; }

	// Content
	public function getName(): string { return (string)($this->data['name'] ?? ''); }
	public function getTripcode(): string { return (string)($this->data['tripcode'] ?? ''); }
	public function getSecureTripcode(): string { return (string)($this->data['secure_tripcode'] ?? ''); }
	public function getCapcode(): string { return (string)($this->data['capcode'] ?? ''); }
	public function getEmail(): string { return (string)($this->data['email'] ?? ''); }
	public function getSubject(): string { return (string)($this->data['sub'] ?? ''); }
	public function getComment(): string { return (string)($this->data['com'] ?? ''); }
	public function getCategory(): string { return (string)($this->data['category'] ?? ''); }
	/** How this post's text columns are stored; drives escaping at render time. */
	public function getTextFormat(): textFormat { return textFormat::fromStored($this->data['text_format'] ?? 0); }
	public function getTag(): string { return (string)($this->data['tag'] ?? ''); }
	public function getIp(): string { return (string)($this->data['host'] ?? ''); }
	/** Short label for the browser that made this post, empty when it kept no token. */
	public function getVisitorTokenHash(): string { return (string)($this->data['visitor_token_hash'] ?? ''); }
	/** Whether the browser was on record at all; false for posts predating the column. */
	public function hasVisitorTokenHash(): bool { return ($this->data['visitor_token_hash'] ?? null) !== null; }
	public function getTimestamp(): string { return (string)($this->data['now'] ?? ''); }
	public function getRoot(): string { return (string)($this->data['root'] ?? ''); }
	/**
	 * Unix time the post was made, converted by MariaDB so its session zone is respected.
	 *
	 * @return int Epoch seconds, 0 when the post has no stored time
	 */
	public function getRootEpoch(): int {
		// the query's own conversion, when the post came from basePostQuery
		if (isset($this->data['root_epoch'])) {
			return (int)$this->data['root_epoch'];
		}

		// other loaders fall back to PHP's reading of the stored time
		$epoch = strtotime($this->getRoot());

		// an empty or unreadable time renders as no timestamp
		return $epoch === false ? 0 : $epoch;
	}
	public function getPassword(): string { return (string)($this->data['pwd'] ?? ''); }
	public function getPosterHash(): string { return (string)($this->data['poster_hash'] ?? ''); }
	public function getCountryCode(): string { return (string)($this->data['country_flag_country'] ?? ''); }
	public function getStoredIpPart(): string { return (string)($this->data['display_ip_ip_part'] ?? ''); }

	// Status/Flags
	public function getStatus(): string { return (string)($this->data['status'] ?? ''); }
	public function getFlags(): FlagHelper { return new FlagHelper($this->getStatus()); }

	// Deletion state
	public function getOpenFlag(): int { return (int)($this->data['open_flag'] ?? 0); }
	public function isFileOnlyDeleted(): bool { return (bool)($this->data['file_only_deleted'] ?? false); }
	public function isByProxy(): bool { return (bool)($this->data['by_proxy'] ?? false); }
	public function isDeleted(): bool { return $this->getOpenFlag() === 1 && !$this->isFileOnlyDeleted(); }
	public function getDeletedBy(): ?int {
		$id = $this->data['deleted_by'] ?? null;
		return $id !== null ? (int)$id : null;
	}

	public function getDeletedByRole(): ?userRole {
		$role = $this->data['deleted_by_role'] ?? null;
		return $role !== null ? userRole::tryFrom((int)$role) : null;
	}

	// Stub drawn in place of a deleted post
	public function getStubKind(): ?string { return $this->data['stub_kind'] ?? null; }

	/** Strip the post down to what its stub draws, so nothing else can reach the page. */
	public function stubAs(string $kind): void {
		$this->data = array_intersect_key($this->data, array_flip(self::STUB_COLUMNS)) + ['stub_kind' => $kind];
		$this->attachments = $this->deletedAttachments = $this->staffNotes = [];
		$this->votes = null;
	}

	// Thread context
	public function getOpNumber(): int { return (int)($this->data['post_op_number'] ?? 0); }

	// Nested data
	public function getAttachments(): array { return $this->attachments; }
	public function getDeletedAttachments(): array { return $this->deletedAttachments; }
	public function getStaffNotes(): array { return $this->staffNotes; }
	public function getVotes(): ?array { return $this->votes; }

	/**
	 * Reports on this post still awaiting review.
	 *
	 * Comes from the reports subquery in basePostQuery::postCentric(), which is only added when a reports
	 * table is configured — so this reads 0 rather than failing when the module is not installed.
	 */
	public function getPendingReportCount(): int { return (int)($this->data['pending_report_count'] ?? 0); }
	public function hasAttachments(): bool { return !empty($this->attachments); }
	public function getAttachmentById(int $id): ?array { return $this->attachments[$id] ?? null; }
	public function getFirstAttachment(): ?array {
		$key = array_key_first($this->attachments);
		return $key !== null ? $this->attachments[$key] : null;
	}

	// Mutators for hydration
	public function addAttachment(int $id, array $attachment): void {
		$this->attachments[$id] = $attachment;
	}

	public function addDeletedAttachment(int $fileId, array $meta): void {
		$this->deletedAttachments[$fileId] = $meta;
	}

	public function addStaffNote(int $noteId, array $note): void {
		if (!isset($this->staffNotes[$noteId])) {
			$this->staffNotes[$noteId] = $note;
		}
	}

	public function setVotes(array $votes): void { $this->votes = $votes; }
	public function setAttachments(array $attachments): void { $this->attachments = $attachments; }
	public function setDeletedAttachments(array $deleted): void { $this->deletedAttachments = $deleted; }

	public function setComment(string $comment): void {
		$this->data['com'] = $comment;
	}

	/**
	 * A copy of this post holding other text, e.g. an older revision to draw.
	 *
	 * @param array<string, string> $values Any of name, email, sub, com, tag.
	 */
	public function withText(array $values): static {
		$copy = clone $this;
		$copy->data = array_intersect_key($values, array_flip(['name', 'tripcode', 'secure_tripcode', 'email', 'sub', 'com', 'tag'])) + $copy->data;
		return $copy;
	}

	/** Protected accessor for subclasses to read from the private data array. */
	protected function get(string $key, mixed $default = null): mixed {
		return $this->data[$key] ?? $default;
	}

	// Dynamic data field access (for JOINed columns like deleted_post_id)
	public function getDeletedPostId(): ?int {
		$val = $this->data['deleted_post_id'] ?? null;
		return $val !== null ? (int)$val : null;
	}

	public function toArray(): array {
		$arr = $this->data;
		$arr['attachments'] = $this->attachments;
		$arr['deleted_attachments'] = $this->deletedAttachments;
		$arr['staff_notes'] = $this->staffNotes;
		if ($this->votes !== null) {
			$arr['votes'] = $this->votes;
		}
		return $arr;
	}

	public function jsonSerialize(): array {
		return $this->toArray();
	}
}
