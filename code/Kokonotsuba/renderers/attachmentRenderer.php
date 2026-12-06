<?php

namespace Kokonotsuba\renderers;

use Kokonotsuba\board\board;
use Kokonotsuba\module_classes\moduleEngine;
use Kokonotsuba\post\attachment\attachment;
use Kokonotsuba\template\templateEngine;

use function Kokonotsuba\libraries\resolveThumbName;
use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\constructAttachment;
use function Kokonotsuba\libraries\attachmentFileExists;
use function Kokonotsuba\libraries\isArchiveFile;
use function Kokonotsuba\libraries\getAttachmentUrl;
use function Puchiko\strings\truncateText;
use function Puchiko\strings\formatFileSize;
use function Puchiko\strings\sanitizeStr;

class attachmentRenderer {
	public function __construct(
		private board $board,
		private moduleEngine $moduleEngine,
		private templateEngine $templateEngine,
		private widgetMenuPolicy $menuPolicy
	) {}

	/**
	 * Html for every attachment on a post, each drawn by generateAttachmentHtml().
	 *
	 * @param array $attachments Attachment rows to draw.
	 * @param bool  $isDeleted   The post is a deleted one shown to staff.
	 * @param bool  $adminMode   The viewer is staff.
	 */
	public function renderAttachments(array $attachments, bool $isDeleted, bool $adminMode): string {
		$html = '';
		$multiple = count($attachments) > 1;

		foreach (array_values($attachments) as $index => $attachment) {
			$html .= $this->generateAttachmentHtml($attachment, $isDeleted, $adminMode, $index, $multiple);
		}

		return $html;
	}

	public function generateAttachmentHtml(
		array $fileData, 
		bool $isDeleted, 
		bool $adminMode, 
		int $index = 0,
		bool $multipleAttachments = false,
	): string {
		// check whether only the attachment is currently deleted
		$isAttachmentDeleted = $fileData['isDeleted'];

		// thumb filename + extension
		$thumbName = resolveThumbName($fileData);

		// Get image URL
		$imageURL = $this->generateImageUrl( 
			$fileData,
			false,
			$isDeleted || $isAttachmentDeleted);

		// get the thumbnail URL
		$thumbURL = $this->generateImageUrl(
			$fileData, 
			true, 
			$isDeleted || $isAttachmentDeleted);

		// build file attachment
		$fileAttachment = constructAttachment($fileData['fileId'], 
			$fileData['postUid'], 
			$fileData['boardUID'], 
			$fileData['fileName'], 
			$fileData['storedFileName'], 
			$fileData['fileExtension'], 
			$fileData['fileMd5'], 
			$fileData['fileWidth'], 
			$fileData['fileHeight'], 
			$fileData['thumbWidth'],
			$fileData['thumbHeight'],
			$fileData['fileSize'], 
			$fileData['mimeType'], 
			$fileData['isHidden'], 
			$fileData['isDeleted'],
			$fileData['timestampAdded']);

		// Attachment bar (if any)
		$fileBarData = $this->handleFileBar($fileData, $imageURL);
		$fileInfoBar = $fileBarData['bar'];

		// check if the image exists
		$imageExists = $this->checkIfAttachmentExists($fileData, $fileAttachment, $isDeleted, $isAttachmentDeleted);

		// Build image html
		$imageHtml = $this->generateImageHTML(
			$fileData['fileExtension'],
			$index,
			$fileData['mimeType'],
			$fileData['thumbWidth'], 
			$fileData['thumbHeight'], 
			$fileData['fileSize'],
			$thumbName,
			$thumbURL,
			$imageURL,
			$imageExists,
			(!$adminMode && $isAttachmentDeleted));
			
		// run attachment hook points — output appends directly to the visible file info bar
		$this->moduleEngine->dispatch('Attachment', [&$fileInfoBar, &$imageHtml, &$imageURL, &$fileData]);

		if($adminMode) {
			$this->moduleEngine->dispatch('ModerateAttachment', [&$fileInfoBar, &$imageHtml, &$imageURL, &$fileData]);
			// run attachment indicator hooks (also rendered directly in the visible bar)
			$this->moduleEngine->dispatch('ModerateAttachmentIndicator', [&$fileInfoBar, &$fileData]);
		}

		// run attachment widget hook points — structured entries pre-rendered as <a> tags for the dropdown
		$attachmentWidgets = [];
		$this->moduleEngine->dispatch('AttachmentWidget', [&$attachmentWidgets, &$fileData]);

		if($adminMode) {
			$this->moduleEngine->dispatch('ModerateAttachmentWidget', [&$attachmentWidgets, &$fileData]);
		}

		// drop the entries this board turns off
		$attachmentWidgets = $this->menuPolicy->filter(widgetMenuPolicy::MENU_ATTACHMENT, $attachmentWidgets);

		$attachmentButtons = $this->buildAttachmentWidgetHtml($attachmentWidgets);
		$noscriptButtons = noscriptWidgetMenu::render($attachmentWidgets);

		// build container css classes and let modules append to them
		$attachmentClasses = 'attachmentContainer';
		if ($multipleAttachments) {
			$attachmentClasses .= ' multiAttachment';
		}
		$this->moduleEngine->dispatch('AttachmentContainerClass', [&$attachmentClasses, &$fileData]);

		// wrap in attachment container
		$attachmentHtml = $this->wrapAttachmentContent(
			$imageHtml, 
			$fileInfoBar,
			$fileBarData['fileSize'],
			$fileBarData['fileDimensions'],
			$attachmentButtons,
			$noscriptButtons,
			$attachmentClasses,
			(int)$fileData['fileId']
		);

		// return html
		return $attachmentHtml;
	}

	private function wrapAttachmentContent(
		string $imageHtml, 
		string $fileInfoBar,
		string $fileSize,
		string $fileDimensions,
		string $attachmentButtons,
		string $noscriptButtons,
		string $attachmentClasses,
		int $fileId
	): string {
		// render attachment buttons through template if there are any
		$buttonsHtml = '';
		if(!empty($attachmentButtons)) {
			$buttonsHtml = $this->templateEngine->ParseBlock('ATTACHMENT_BUTTONS', [
				'{$BUTTONS}' => $attachmentButtons,
				'{$NOSCRIPT_BUTTONS}' => $noscriptButtons,
			]);
		}

		// render attachment container
		return $this->templateEngine->ParseBlock('ATTACHMENT_CONTAINER', [
			'{$ATTACHMENT_CLASSES}' => $attachmentClasses,
			// the front-end addresses an attachment by its file id
			'{$FILE_ID}' => sanitizeStr((string)$fileId),
			'{$FILE_INFO_BAR}' => $fileInfoBar,
			'{$FILE_SIZE}' => $fileSize,
			'{$FILE_DIMENSIONS}' => $fileDimensions,
			'{$ATTACHMENT_BUTTONS}' => $buttonsHtml,
			'{$IMAGE_HTML}' => $imageHtml,
		]);
	}

	private function checkIfAttachmentExists(
		array $attachmentData, 
		attachment $fileAttachment, 
		bool $isDeleted,
		bool $fileOnlyDeleted,
	): bool {
		// if its being served live
		if($isDeleted || $fileOnlyDeleted) {
			// get the path
			$attachmentPath = $fileAttachment->getPath();

			// check if it exists
			$imageExists = file_exists($attachmentPath);
		} 
		// if its being served through the web server like normal then use function to check if it exists
		else {
			$imageExists = attachmentFileExists($attachmentData);
		}

		// return result
		return $imageExists;
	}

	private function handleFileBar(?array $fileData, string $imageURL): array {
		// return blank if the file data is null
		if($fileData === null) {
			return ['bar' => '', 'fileSize' => '', 'fileDimensions' => ''];
		}

		// format file size
		$formattedFileSize = formatFileSize($fileData['fileSize']);

		// image dimensions
		$fileDimensions = ($this->board->getConfigValue('SHOW_IMGWH') && ($fileData['fileWidth'] || $fileData['fileHeight'])) 
			? ', ' . $fileData['fileWidth'] . 'x' . $fileData['fileHeight'] 
			: '';

		// generate file bar html 
		$imageBar = $this->buildAttachmentBar(
			$fileData['storedFileName'], 
			$fileData['fileExtension'], 
			$fileData['fileName'], 
			$imageURL);

		// return generated file bar with size info
		return [
			'bar' => $imageBar,
			'fileSize' => sanitizeStr($formattedFileSize),
			'fileDimensions' => sanitizeStr($fileDimensions),
		];
	}

	/**
	 * Generates the appropriate HTML <a><img></a> tag for a post image or thumbnail,
	 * depending on the file type, thumbnail availability, and file deletion status.
	 */
	private function generateImageHTML(string $ext,
		int $index,
		?string $mimeType,   
		int $tw, 
		int $th, 
		string  $imgsize, 
		string $thumbName, 
		string $thumbURL,
		string $imageURL,
		bool $imageExists,
		bool $fileDeleted): string {
		// Case: File has been deleted, use placeholder image
		if ($fileDeleted) {
			$thumbURL = $this->board->getConfigValue('STATIC_URL') . 'image/filedeleted.gif';
			return $this->buildImageTag($imageURL, $thumbURL, $imgsize, $index, $ext, 200, 150);
		}
		// Case: File does not exist, use placeholder image
		elseif (!$imageExists) {
			$thumbURL = $this->board->getConfigValue('STATIC_URL') . 'image/nofile.gif';
			return $this->buildImageTag($imageURL, $thumbURL, $imgsize, $index, $ext, 200, 150);
		}
		// Case: Thumbnail exists and dimensions are known
		elseif ($tw && $th && !empty($thumbName)) {
			return $this->buildImageTag($imageURL, $thumbURL, $imgsize, $index, $ext, $tw, $th, 'Click to show full image');
		}
		// Case: Special handling for SWF files
		elseif ($ext === "swf") {
			$thumbURL = $this->board->getConfigValue('SWF_THUMB');
			return $this->buildImageTag($imageURL, $thumbURL, 'SWF Embed', $index, $ext, 128, 128);
		}
		// Case: Handling for audio files
		elseif (!is_null($mimeType) && str_contains($mimeType, 'audio')) {
			// get audio thumbnail
			$thumbURL = $this->board->getConfigValue('AUDIO_THUMB');
			
			// then build image tag
			return $this->buildImageTag($imageURL, $thumbURL, 'Audio file', $index, $ext, 128, 128);
		} elseif (!is_null($mimeType) && isArchiveFile($ext, $mimeType)) {
			// get archive thumbnail
			$thumbURL = $this->board->getConfigValue('ARCHIVE_THUMB');

			// then build archive thumb image tag
			return $this->buildImageTag($imageURL, $thumbURL, 'Archive file', $index, $ext, 128, 128);
		}
		// Case: No thumbnail available, use generic placeholder
		elseif (!$thumbName) {
			$thumbURL = $this->board->getConfigValue('STATIC_URL') . 'image/nothumb.gif';
			return $this->buildImageTag($imageURL, $thumbURL, $imgsize, $index, $ext);
		}

		// Default fallback (shouldn't be reached under normal conditions)
		return '';
	}

	/**
	 * Builds an HTML anchor tag wrapping an image, with optional sizing and tooltip.
	 */
	private function buildImageTag(
		?string $imageURL, 
		?string $thumbURL, 
		?string $altText, 
		int $index,
		?string $extension,
		?int $width = null, 
		?int $height = null, 
		?string $title = null
	): string {
		// build width/height attribute string
		$imgDimensions = ($width && $height) ? 'width="' . $width . '" height="' . $height . '"' : '';

		return $this->templateEngine->ParseBlock('ATTACHMENT_IMAGE', [
			'{$IMAGE_URL}' => $imageURL,
			'{$THUMB_URL}' => $thumbURL,
			'{$ALT_TEXT}' => $altText,
			'{$ATTACHMENT_INDEX}' => sanitizeStr($index),
			'{$EXTENSION}' => sanitizeStr($extension),
			'{$IMG_DIMENSIONS}' => $imgDimensions,
			'{$IMG_TITLE}' => $title ?? '',
		]);
	}

	/**
	 * Builds the attachment/file download bar with filename and size info.
	*/
	private function buildAttachmentBar(string $tim, string $ext, string $fname, string $imageURL): string {
		// add a dot (full stop) if the extension
		// (compatability)
		$fullStop = str_contains($ext, '.') ? '' : '.';
		// if the filename isn't set, then use unix timestamp
		if (!isset($fname)) $fname = $tim;

		// Max file name length before truncating
		$maxLength = 40;

		// truncate the file name as per maxLength
		$truncated = truncateText($fname, $maxLength);

		$truncated .= $fullStop . $ext;
		$fname .= $fullStop . $ext;

		// complete JS string literals, escaped again for the attribute they sit in
		$fnameJS = $this->jsStringAttribute($fname);
		$truncatedJS = $this->jsStringAttribute($truncated);

		return $this->templateEngine->ParseBlock('ATTACHMENT_BAR', [
			'{$IMG_FILENAME_LABEL}' => _T('img_filename'),
			'{$IMAGE_URL}' => sanitizeStr($imageURL),
			'{$FNAME_JS}' => $fnameJS,
			'{$TRUNCATED_JS}' => $truncatedJS,
			'{$TRUNCATED}' => sanitizeStr($truncated),
			'{$FNAME}' => sanitizeStr($fname),
		]);
	}

	/**
	 * A value as a JS string literal for an inline handler attribute: json_encode makes the
	 * literal (backslashes and quotes included), sanitizeStr makes it safe inside the attribute.
	 *
	 * @param string $value Text to embed.
	 * @return string Quoted literal, HTML-escaped.
	 */
	private function jsStringAttribute(string $value): string {
		// invalid UTF-8 would make json_encode fail, so it is substituted
		$literal = json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);

		return sanitizeStr((string)$literal);
	}

	public function generateImageUrl(
		array $attachment,
		bool $isThumb,
		bool $serveThroughPHP): string {
		// return empty string if attachment is empty
		if(empty($attachment)) {
			return '';
		}

		// url of the image to be served
		$imageURL = '';

		// serve through a module hook point with Content-Type http header
		if($serveThroughPHP) {
			// dipatch hook point
			// primarily just for the imageServer module
			$this->moduleEngine->dispatch('ImageUrl', [&$imageURL, $attachment['fileId'], $isThumb]);
		} 
		// otherwise just generate the regular URL to the image on the server
		else {
			// get the url directly to the image file  
			$imageURL = getAttachmentUrl($attachment, $isThumb);
		}

		// allow modules to override the final URL regardless of serving method
		$this->moduleEngine->dispatch('FileUrl', [&$imageURL, $attachment, $isThumb]);

		// return generated image url
		return $imageURL;
	}

	private function buildAttachmentWidgetHtml(array $widgets): string {
		$html = '';

		foreach ($widgets as $w) {
			$href    = $w['href'] ?? '';
			$action  = $w['action'] ?? '';
			$label   = $w['label'] ?? '';
			$subMenu = $w['subMenu'] ?? '';
			$params  = $w['params'] ?? [];

			$targetAttr = '';
			if (isset($params['target'])) {
				$targetAttr = ' target="' . sanitizeStr($params['target']) . '"';
				unset($params['target']);
			}

			$paramAttrs = '';
			foreach ($params as $key => $value) {
				$paramAttrs .= ' data-param-' . sanitizeStr($key) . '="' . sanitizeStr((string)$value) . '"';
			}

			$html .= '<a href="' . sanitizeStr($href) . '"'
				. ' data-action="' . sanitizeStr($action) . '"'
				. ' data-label="' . sanitizeStr($label) . '"'
				. ' data-subMenu="' . sanitizeStr($subMenu) . '"'
				. $targetAttr
				. $paramAttrs
				. '>' . sanitizeStr($label) . '</a>';
		}

		return $html;
	}
}