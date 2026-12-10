	<hr class="threadSeparator">
	<div class="spamHit" id="hit{$ID}">
		<div class="tableViewportWrapper">
		<table class="spamHitFields postlists">
			<tbody class="spamHitMeta">
				<tr><th colspan="2" scope="rowgroup" class="spamHitGroupHeader">Hit <a href="{$HIT_URL}">#{$ID}</a></th></tr>
				<tr><th scope="row">Hit at</th><td>{$HIT_AT}</td></tr>
				<tr><th scope="row">Board</th><td>{$BOARD_UID}</td></tr>
				<tr><th scope="row">Rule</th><td>{$RULE_LINK} ({$MATCH_TYPE}, {$RULE_ACTION}<!--&IF($BAN_ID,', ban #{$BAN_ID}','')-->)</td></tr>
				<tr><th scope="row">Pattern</th><td><code>{$RULE_PATTERN}</code></td></tr>
				<tr><th scope="row">Matched on</th><td><b>{$HIT_FIELD}</b></td></tr>
				<!--&IF($IP,'<tr><th scope="row">IP</th><td>{$IP}</td></tr>','')-->
			</tbody>
			<tbody class="spamHitPost">
				<tr><th colspan="2" scope="rowgroup" class="spamHitGroupHeader">Post</th></tr>
				<tr><th scope="row">Name</th><td class="spamHitText">{$NAME}</td></tr>
				<tr><th scope="row">Email</th><td class="spamHitText">{$EMAIL}</td></tr>
				<tr><th scope="row">Subject</th><td class="spamHitText">{$SUBJECT}</td></tr>
				<tr><th scope="row">Comment</th><td class="spamHitText">{$COMMENT}</td></tr>
				<tr><th scope="row">File names</th><td class="spamHitText">{$FILENAMES}</td></tr>
			</tbody>
		</table>
		</div>
	</div>
