<tr class="{$APPROVED_CLASS}">
	<td><input type="checkbox" name="selected_ids[]" value="{$ID}"></td>
	<td>{$DATE}</td>
	<!--&IF($SHOW_PRESET_COLUMN,'<td>{$PRESET_LABEL}</td>','')-->
	<td>{$FILE_NAME}</td>
	<!--&IF($LINK_CELL,'<td><a href="{$LINK}" target="_blank" rel="noopener noreferrer">{$LINK}</a></td>','')-->
	<!--&IF($DASH_CELL,'<td>&mdash;</td>','')-->
	<td>{$IS_APPROVED}</td>
	<td>{$IS_ACTIVE}</td>
	<td><img src="{$IMAGE_URL}" width="{$BANNER_WIDTH}" height="{$BANNER_HEIGHT}" loading="lazy"></td>
</tr>
