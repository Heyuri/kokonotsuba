<?php

namespace Kokonotsuba\Modules\bbCode;

use function Puchiko\regex\splitOrKeep;

/**
 * Turns a comment's BBCode into a well-nested tag stream before the tag regexes run.
 *
 * Both passes are bounded: tags nested deeper than MAX_DEPTH are printed as text, and tags the
 * passes add themselves (closing and reopening around a misnest or a block) draw from a byte
 * budget, so the output can only grow by a fixed amount however the input is built. A closer
 * with no opener is printed as text and leaves the open tags alone.
 */
final class bbCodeBalancer {
	/** Deepest nesting kept as markup; deeper tags are printed as text. */
	public const MAX_DEPTH = 16;

	/** Bytes of tags each pass may add while repairing nesting. */
	public const REPAIR_BYTE_BUDGET = 16384;

	/** One BBCode tag, opening or closing, with an optional =attribute. */
	private const TAG_PATTERN = '/(\[\/?[a-zA-Z0-9]+\b(?:=[^\]]+)?\])/i';

	/** Parts of a single tag token. */
	private const TAG_PARTS = '/^\[(\/)?([a-zA-Z0-9]+)(=[^\]]+)?\]$/';

	/** Tags whose nesting is repaired; anything else is plain text to these passes. */
	private const SUPPORTED_TAGS = [
		'b' => true, 'i' => true, 'spoiler' => true, 'h' => true, 'color' => true, 'colorbg' => true,
		'neon' => true, 'textshadow' => true, 'party' => true, 'echo' => true, 's' => true, 'u' => true,
		's1' => true, 's2' => true, 's3' => true, 's4' => true, 's5' => true, 's6' => true, 's7' => true,
		'code' => true, 'pre' => true, 'aa' => true, 'kao' => true, 'sw' => true, 'quote' => true,
		'ruby' => true, 'rt' => true, 'rp' => true, 'scroll' => true, 'p' => true, 'email' => true,
	];

	/** Inline tags closed before a block opens and reopened after it. Spoiler is left wrapping the block so its text stays hidden. */
	private const INLINE_TAGS = [
		'b' => true, 'i' => true, 'u' => true, 's' => true, 'h' => true, 'color' => true, 'colorbg' => true,
		'neon' => true, 'textshadow' => true, 'party' => true, 'echo' => true, 's1' => true, 's2' => true,
		's3' => true, 's4' => true, 's5' => true, 's6' => true, 's7' => true, 'ruby' => true, 'rt' => true,
		'rp' => true, 'kao' => true,
	];

	/** Block tags inline tags must not wrap. */
	private const BLOCK_TAGS = [
		'code' => true, 'pre' => true, 'aa' => true, 'sw' => true, 'quote' => true, 'scroll' => true,
	];

	/** @var array<int, array{tag: string, attr: string, full: string, silent: bool}> Open tags, innermost last. */
	private array $stack = [];

	/** Text built by the running pass. */
	private string $output = '';

	/** Bytes the running pass may still add. */
	private int $budget = 0;

	/** Block nesting depth during the unwrap pass. */
	private int $blockDepth = 0;

	/** Whether the unwrap pass closed the inline tags around the current block. */
	private bool $inlineClosed = false;

	/**
	 * Repair misnested and unclosed tags.
	 *
	 * @param string $text Comment HTML with BBCode.
	 * @return string The same text with every supported tag matched.
	 */
	public function balance(string $text): string {
		// fresh state for this comment
		$this->startPass();

		// tags come back as their own parts
		$parts = splitOrKeep(self::TAG_PATTERN, $text, PREG_SPLIT_DELIM_CAPTURE);

		// handle each piece in order
		foreach ($parts as $part) {
			$this->balancePart($part);
		}

		// close whatever the poster left open
		$this->closeAll();

		return $this->output;
	}

	/**
	 * Close inline tags before a block tag and reopen them after it.
	 *
	 * @param string $text Balanced BBCode from balance().
	 * @return string Text where no inline tag wraps a block tag.
	 */
	public function unwrapBlocks(string $text): string {
		// fresh state for this comment
		$this->startPass();

		// tags come back as their own parts
		$parts = splitOrKeep(self::TAG_PATTERN, $text, PREG_SPLIT_DELIM_CAPTURE);

		// handle each piece in order
		foreach ($parts as $part) {
			$this->unwrapPart($part);
		}

		return $this->output;
	}

	/**
	 * Reset the per-pass state.
	 *
	 * @return void
	 */
	private function startPass(): void {
		$this->stack = [];

		$this->output = '';

		$this->budget = self::REPAIR_BYTE_BUDGET;

		$this->blockDepth = 0;

		$this->inlineClosed = false;
	}

	/**
	 * Split one token into tag name, closing flag and attribute.
	 *
	 * @param string $part A piece of the split comment.
	 * @return array{tag: string, closing: bool, attr: string, full: string}|null Null for text or a tag these passes ignore.
	 */
	private function parseTag(string $part): ?array {
		// plain text never starts with a bracket match
		if (preg_match(self::TAG_PARTS, $part, $m) !== 1) {
			return null;
		}

		$tag = strtolower($m[2]);

		$closing = $m[1] === '/';

		$attr = $m[3] ?? '';

		// unknown tags and closers carrying an attribute stay text
		$isIgnored = !isset(self::SUPPORTED_TAGS[$tag]) || ($closing && $attr !== '');
		if ($isIgnored) {
			return null;
		}

		return ['tag' => $tag, 'closing' => $closing, 'attr' => $attr, 'full' => $part];
	}

	/**
	 * Print a tag as text so no later pass reads it as markup.
	 *
	 * @param string $full The tag as typed.
	 * @return string The tag with its bracket encoded.
	 */
	private function asText(string $full): string {
		return '&#91;' . substr($full, 1);
	}

	/**
	 * Balance pass: route one part.
	 *
	 * @param string $part A piece of the split comment.
	 * @return void
	 */
	private function balancePart(string $part): void {
		$token = $this->parseTag($part);

		// text and ignored tags pass through
		if ($token === null) {
			$this->output .= $part;
			return;
		}

		// closers and openers have their own rules
		if ($token['closing']) {
			$this->handleCloser($token);
		} else {
			$this->handleOpener($token);
		}
	}

	/**
	 * Balance pass: push an opener, printing it as text past MAX_DEPTH.
	 *
	 * @param array{tag: string, closing: bool, attr: string, full: string} $token The opening tag.
	 * @return void
	 */
	private function handleOpener(array $token): void {
		// too deep: keep it as text
		if (count($this->stack) >= self::MAX_DEPTH) {
			$this->output .= $this->asText($token['full']);
			return;
		}

		// an identical tag already open adds nothing, so it and its closer are dropped
		$silent = $this->isAlreadyOpen($token['tag'], $token['attr']);

		$this->stack[] = ['tag' => $token['tag'], 'attr' => $token['attr'], 'full' => $token['full'], 'silent' => $silent];

		$this->emitUnlessSilent($token['full'], $silent);
	}

	/**
	 * Balance pass: match a closer to its opener, repairing a misnest.
	 *
	 * @param array{tag: string, closing: bool, attr: string, full: string} $token The closing tag.
	 * @return void
	 */
	private function handleCloser(array $token): void {
		$index = $this->findOpen($token['tag']);

		// nothing to close: show the closer and leave the stack alone
		if ($index === null) {
			$this->output .= $this->asText($token['full']);
			return;
		}

		// the common case: it closes the innermost tag
		if ($index === count($this->stack) - 1) {
			$open = array_pop($this->stack);
			$this->emitUnlessSilent($token['full'], $open['silent']);
			return;
		}

		$this->closeMisnested($index, $token['full']);
	}

	/**
	 * Close the tags opened inside the matched one, close it, then reopen them.
	 *
	 * @param int $index Stack index of the tag being closed.
	 * @param string $full The closer as typed.
	 * @return void
	 */
	private function closeMisnested(int $index, string $full): void {
		$inside = array_slice($this->stack, $index + 1);

		// out of budget: show the closer as text, nesting stays as it was
		if (!$this->spendBudget($this->repairCost($inside))) {
			$this->output .= $this->asText($full);
			return;
		}

		// drop the matched tag and everything inside it from the stack
		$matched = $this->stack[$index];
		$this->stack = array_slice($this->stack, 0, $index);

		$this->emitClosers(array_reverse($inside));

		$this->emitUnlessSilent($full, $matched['silent']);

		$this->reopen($inside);
	}

	/**
	 * Bytes a close-and-reopen of these tags adds.
	 *
	 * @param array<int, array{tag: string, attr: string, full: string, silent: bool}> $entries Open tags.
	 * @return int Byte count.
	 */
	private function repairCost(array $entries): int {
		$cost = 0;

		// a closer and the reopened tag per entry
		foreach ($entries as $entry) {
			$cost += strlen($entry['full']) + strlen($entry['tag']) + 3;
		}

		return $cost;
	}

	/**
	 * Take bytes from the pass budget.
	 *
	 * @param int $bytes Bytes needed.
	 * @return bool False when the budget cannot cover them.
	 */
	private function spendBudget(int $bytes): bool {
		// refuse without spending
		if ($bytes > $this->budget) {
			return false;
		}

		$this->budget -= $bytes;

		return true;
	}

	/**
	 * Print the closer of each entry, skipping dropped duplicates.
	 *
	 * @param array<int, array{tag: string, attr: string, full: string, silent: bool}> $entries Tags, in the order to close.
	 * @return void
	 */
	private function emitClosers(array $entries): void {
		foreach ($entries as $entry) {
			$this->emitUnlessSilent('[/' . $entry['tag'] . ']', $entry['silent']);
		}
	}

	/**
	 * Push the entries back on the stack and print their openers.
	 *
	 * @param array<int, array{tag: string, attr: string, full: string, silent: bool}> $entries Tags, outermost first.
	 * @return void
	 */
	private function reopen(array $entries): void {
		foreach ($entries as $entry) {
			$this->stack[] = $entry;
			$this->emitUnlessSilent($entry['full'], $entry['silent']);
		}
	}

	/**
	 * Close every tag still open at the end of the comment.
	 *
	 * @return void
	 */
	private function closeAll(): void {
		$this->emitClosers(array_reverse($this->stack));

		$this->stack = [];
	}

	/**
	 * Append a tag unless it belongs to a dropped duplicate.
	 *
	 * @param string $tag Tag text.
	 * @param bool $silent Whether the entry was dropped.
	 * @return void
	 */
	private function emitUnlessSilent(string $tag, bool $silent): void {
		if (!$silent) {
			$this->output .= $tag;
		}
	}

	/**
	 * Index of the innermost open tag with this name.
	 *
	 * @param string $tag Tag name.
	 * @return int|null Null when none is open.
	 */
	private function findOpen(string $tag): ?int {
		// innermost first
		for ($i = count($this->stack) - 1; $i >= 0; $i--) {
			if ($this->stack[$i]['tag'] === $tag) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Whether a tag with the same name and attribute is open and printed.
	 *
	 * @param string $tag Tag name.
	 * @param string $attr Attribute including '=', or ''.
	 * @return bool
	 */
	private function isAlreadyOpen(string $tag, string $attr): bool {
		foreach ($this->stack as $entry) {
			if (!$entry['silent'] && $entry['tag'] === $tag && $entry['attr'] === $attr) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Unwrap pass: route one part.
	 *
	 * @param string $part A piece of the balanced comment.
	 * @return void
	 */
	private function unwrapPart(string $part): void {
		$token = $this->parseTag($part);

		$tag = $token['tag'] ?? '';

		// blocks and top-level inline tags are tracked, the rest passes through
		if (isset(self::BLOCK_TAGS[$tag])) {
			$this->unwrapBlockTag($token);
		} elseif (isset(self::INLINE_TAGS[$tag]) && $this->blockDepth === 0) {
			$this->trackInlineTag($token);
		}

		$this->output .= $part;

		// reopen the inline tags once the outermost block has closed
		if (isset(self::BLOCK_TAGS[$tag]) && $token['closing'] && $this->blockDepth === 0) {
			$this->reopenInline();
		}
	}

	/**
	 * Unwrap pass: count block depth and close inline tags before the outermost block.
	 *
	 * @param array{tag: string, closing: bool, attr: string, full: string} $token The block tag.
	 * @return void
	 */
	private function unwrapBlockTag(array $token): void {
		// a closer only lowers the depth; reopening happens after it is printed
		if ($token['closing']) {
			$this->blockDepth = max(0, $this->blockDepth - 1);
			return;
		}

		// entering the outermost block
		if ($this->blockDepth === 0) {
			$this->closeInline();
		}

		$this->blockDepth++;
	}

	/**
	 * Unwrap pass: remember inline tags opened outside blocks.
	 *
	 * @param array{tag: string, closing: bool, attr: string, full: string} $token The inline tag.
	 * @return void
	 */
	private function trackInlineTag(array $token): void {
		// an opener goes on the stack
		if (!$token['closing']) {
			$this->stack[] = ['tag' => $token['tag'], 'attr' => $token['attr'], 'full' => $token['full'], 'silent' => false];
			return;
		}

		// a closer removes its innermost opener
		$index = $this->findOpen($token['tag']);
		if ($index !== null) {
			array_splice($this->stack, $index, 1);
		}
	}

	/**
	 * Close the open inline tags before a block, if the budget allows.
	 *
	 * @return void
	 */
	private function closeInline(): void {
		// nothing open, or no budget left: the block stays wrapped
		$this->inlineClosed = $this->stack !== [] && $this->spendBudget($this->repairCost($this->stack));
		if (!$this->inlineClosed) {
			return;
		}

		$this->emitClosers(array_reverse($this->stack));
	}

	/**
	 * Reopen the inline tags closeInline() closed.
	 *
	 * @return void
	 */
	private function reopenInline(): void {
		// they were never closed
		if (!$this->inlineClosed) {
			return;
		}

		$this->inlineClosed = false;

		// reprint each opener in order
		foreach ($this->stack as $entry) {
			$this->output .= $entry['full'];
		}
	}
}
