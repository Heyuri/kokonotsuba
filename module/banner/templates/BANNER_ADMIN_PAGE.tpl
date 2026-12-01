{$PRESET_NAV}

<!--&IF($SHOW_UPLOAD,'<!--&BANNER_SUBMIT_FORM/-->','')-->

<form id="banneradminform" action="{$MODULE_PAGE_URL}" method="POST">
	{$CSRF_TOKEN}
	<h3>All Banners</h3>
	<!--&IF($EMPTY,'','<!--&BANNER_ADMIN_BUTTONS/-->')-->
	<div class="tableViewportWrapper">
	<table class="postlists" id="banneradminlist">
		<thead>
			<tr>
				<th>Select</th>
				<th>Date Submitted</th>
				<!--&IF($SHOW_PRESET_COLUMN,'<th>Preset</th>','')-->
				<th>File Name</th>
				<!--&IF($SHOW_LINK_COLUMN,'<th>Destination Link</th>','')-->
				<th>Approved</th>
				<th>Enabled</th>
				<th>Preview</th>
			</tr>
		</thead>
		<tbody>
			<!--&FOREACH($ROWS,'BANNER_ADMIN_ROW')-->
			<!--&IF($EMPTY,'<tr><td colspan="{$COLUMN_COUNT}">No banners submitted yet.</td></tr>','')-->
		</tbody>
	</table>
	</div>
	<!--&IF($EMPTY,'','<!--&BANNER_ADMIN_BUTTONS/-->')-->
</form>
