<?php
/*
Pixmicat! language file - English (U.S.) [en_US]
*/

namespace Kokonotsuba\lang;

if (!isset($language)) $language = Array();

$language['board_not_found']            = 'Board not found!';
$language['no_boards_found']            = 'Boards not found!';
$language['error_board_api']            = 'Error during rendering of board API';
$language['error_invalid_board_id']     = 'Invalid board UID!';
$language['error_invalid_board_endpoint'] = 'Invalid board API endpoint page';
$language['error_invalid_thread_id']    = 'Invalid thread ID supplied to system';
$language['error_post_not_found']       = 'That post could not be found.';
$language['invalid_request_method']     = 'Invalid request method.';
$language['csrf_failed']                = 'Your session token is missing or expired. Reload the page and try again.';
$language['cross_site_request_refused'] = 'This request came from another site and was refused. Post from the board page itself.';
$language['invalid_action']             = 'Invalid action.';
$language['page_not_found']				= 'Sorry, the page you requested is not found.';
$language['thread_not_found']			= 'Thread not found!';
$language['thread_deleted']			    = 'This thread was deleted!';
$language['del_head']					= 'Delete post: ';
$language['del_img_only']				= 'File only';
$language['del_pass']					= 'Password: ';
$language['del_btn']					= 'Submit';
$language['prev_page']					= 'Previous';
$language['first_page']					= 'First';
$language['all_pages']					= 'ALL';
$language['next_page']					= 'Next';
$language['last_page']					= 'Last';
$language['img_sample']					= 'Thumbnail';
$language['img_filename']				= 'File: ';
$language['reply_btn']					= 'Reply';
$language['recent_btn']                 = 'Last %s posts';
$language['warn_sizelimit']				= 'Image will be deleted soon because of the storage limit of image.';
$language['warn_oldthread']				= 'Marked for deletion (Old)';
$language['warn_locked']				= 'Thread is locked by administrator.';
$language['notice_omitted']				= '%1$s posts omitted. Click Reply to view.';
$language['notice_viewing_page']		= 'Viewing page %1$s out of %2$s';
$language['notice_viewing_last_posts']	= 'Viewing last %1$s %2$s';
$language['post_name']					= 'Name: ';
$language['post_category']				= 'Category: ';
$language['regist_notpost']				= 'Please use the form on the board to submit.';
$language['regist_nospam']				= 'Anti Spambot system activated.';
$language['regist_ipfiltered']			= 'Your connection is refused. Reason: %1$s';
$language['regist_wordfiltered']		= 'Banned words is found, cannot submit.';
$language['regist_upload_exceedphp']	= 'Upload failed.<br>File size exceeds server limitation.';
$language['regist_upload_exceedcustom']	= 'Upload failed.<br>File size exceeds limitation.';
$language['regist_upload_too_many_pixels']	= 'Upload failed.<br>The image is too large to process (more than %s pixels).';
$language['regist_upload_bad_image']	= 'Upload failed.<br>The image could not be processed.';
$language['regist_upload_incompelete']	= 'Upload failed.<br>Incomplete upload. Please retry.';
$language['regist_upload_direrror']		= 'Upload failed.<br>Wrong setting of upload temporary directory. Please contact the system administrator.';
$language['regist_upload_noimg']		= 'New threads require an image!';
$language['regist_upload_filenotfound']	= 'Upload failed.<br>Server disabled file uploading, permission denied, or unsupported format.';
$language['regist_upload_killincomp']	= 'NOTICE: Your sending was canceled because of the incorrect file size.';
$language['regist_upload_notimage']		= 'Upload failed.<br>Files other than image is not accepted.';
$language['regist_upload_notsupport']	= 'Unsupported file (%1$s - %2$s)';
$language['regist_upload_blocked']		= 'Upload failed.<br>Uploading this image is blocked.';
$language['regist_uploaded']			= 'Image %1$s uploaded.<br>';
$language['regist_sakuradetected']		= 'Big5 sakura Japanese characters detected.';
$language['regist_withoutname']			= 'Please fill your name.';
$language['regist_withoutcomment']		= 'Please fill comment field if you don\'t upload an image.';
$language['regist_withouttag']			= 'Please select a tag for your thread.';
$language['regist_withoutimage']		= 'Please select an image.';
$language['regist_nametoolong']			= 'Name is too long.';
$language['regist_emailtoolong']		= 'E-mail is too long.';
$language['regist_topictoolong']		= 'Subject is too long.';
$language['regist_passtoolong']		= 'Password is too long.';
$language['regist_longthreadnum']		= 'The thread you reply may be wrong.';
$language['admin']						= 'Admin';
$language['deletor']					= 'Mod';
$language['trip_pre']					= '◆';
$language['trip_pre_fake']				= '◇';
$language['cap_char']					= '★';
$language['cap_char_fake']				= '☆';
$language['regist_commenttoolong']		= 'Comment is too long.';
$language['notice_incompletefile']		= 'NOTICE: Incomplete image.';
$language['sun']						= 'Sun';
$language['mon']						= 'Mon';
$language['tue']						= 'Tue';
$language['wed']						= 'Wed';
$language['thu']						= 'Thu';
$language['fri']						= 'Fri';
$language['sat']						= 'Sat';
$language['regist_successivepost']		= 'Please wait for a while for continuous posting';
$language['regist_duplicatefile']		= 'Upload failed.<br>Same file uploaded lately';
$language['regist_threaddeleted']		= 'This thread has been deleted';
$language['regist_threadlocked']		= 'Thread is locked by administrator';
$language['regist_thread_too_old']		= 'This thread is too old to recieve replies';
$language['regist_redirect']			= '%1$s Redirecting... <p>If your browser don\'t redirect for you, please click: <a href="%2$s">Return</a></p>';
$language['del_notchecked']				= 'Nothing selected for deletion. Please go back and select again.';
$language['del_wrongpwornotfound']		= 'No such post or wrong password.';
$language['del_too_many_selected']	= 'Too many posts selected. Delete at most %s at a time.';
$language['del_success']				= 'Post deleted successfully';
$language['del_timeexceeded']			= 'Post is too old to delete';
$language['del_restored_locked']		= 'This post can no longer be deleted';
$language['admin_wrongpassword']		= 'Wrong password';
$language['return']						= 'Return';
$language['admin_remake']				= 'Rebuild';
$language['admin_frontendmanage']		= 'Front-End Manage (Sign in needed)';
$language['admin_delete']				= 'Delete';
$language['admin_top']					= 'Administrator mode';
$language['admin_logged_in_as']			= 'Logged in as %1$s (%2$s)';
$language['admin_logout']			    = 'Log out';
$language['login_throttled']            = 'Too many failed login attempts. Please wait %d seconds before trying again.';
$language['login_failure_warning']      = 'Warning: there have been %1$d failed login attempts on your account from %2$d IP address(es) since you were last notified. Make sure your password is long, unique and not shared with any other site.';
$language['login_failure_warning_last'] = 'The most recent attempt was at %s.';
$language['admin_manageposts']			= 'Manage posts';
$language['admin_optimize']				= 'Optimize';
$language['admin_check']				= 'Check data source';
$language['admin_repair']				= 'Repair data source';
$language['admin_export']				= 'Export data';
$language['admin_verify_btn']			= 'Login';
$language['admin_archive']				= '<th>Archive</th>';
$language['admin_notices']				= '<ul><li>If you want to delete a post, check the "delete" checkbox before that post and click Submit button.</li><li>If you want to delete image only, please check "Delete image only" checkbox and follow normal deletion procedures.</li><li>If you want to lock/unlock a thread, please check "Stop" checkbox of that thread and click "Submit" button.</li><li>Please press "Update" after managing posts.</li></ul>';
$language['admin_submit_btn']			= 'Submit';
$language['admin_reset_btn']			= 'Reset';
$language['admin_list_header']			= '<th class="colFunc">Func</th><th class="colDel">Del</th><th class="colBoard">Board</th><th class="colDate">Date</th><th class="colSub">Subject</th><th class="colName">Name</th><th class="colComment">Comment</th><th class="colHost">Host</th><th class="colBrowser">Browser</th><th class="colImage"><div>Image (Bytes)</div><div>MD5 checksum</div></th>';
$language['admin_archive_btn']			= 'A';
$language['admin_stop_btn']				= 'Stop';
$language['admin_totalsize']			= '[Total size of images: <b>%1$s</b> KB ]';
$language['search_disabled']			= 'Search is disabled!';
$language['search_top']					= 'Search';
$language['search_notice']				= '<li>Enter keywords into the desired fields, then press the <q>Search</q> button.</li><li>The <i>General</i> field will search all available text fields.</li><li>Separate multiple keywords with spaces. <i>Match mode</i> chooses whether posts must contain <q>all</q> (AND) or <q>any</q> (OR) of them.</li><li>Prefix a keyword with <q>-</q> to exclude posts that contain it (e.g. <q>cat -dog</q>).</li><li>You can choose to match whole words, and also choose which boards to return posts from.</li><li>The <i>From</i> and <i>To</i> dates limit results to posts made in that range (both days included). A date range works on its own, without any keywords.</li><li>Note: keywords shorter than 3 characters and very common words are ignored.</li>';
$language['search_keyword']				= 'Keyword';
$language['search_target']				= 'Target';
$language['search_target_comment']		= 'Comment';
$language['search_target_name']			= 'Name';
$language['search_target_email']		= 'E-mail';
$language['search_target_file_name']	= 'File name';
$language['search_target_subject']		= 'Subject';
$language['search_target_number']		= 'No.';
$language['search_target_general']		= 'General';
$language['search_target_date_from']	= 'From';
$language['search_target_date_to']		= 'To';
$language['search_target_matchword']	= 'Match whole words';
$language['search_target_matchmode']	= 'Match mode';
$language['search_matchmode_and']		= 'All keywords (AND)';
$language['search_matchmode_or']		= 'Any keyword (OR)';
$language['search_target_opening_post'] = 'Only opening posts';
$language['search_target_tag']			= 'Tag';
$language['search_tag_all']				= 'All tags';
$language['search_submit_btn']			= 'Search';
$language['search_notfound']			= 'No search results for the specified keyword(s).';
$language['search_back']				= 'Back';
$language['category_nokeyword']			= 'Please enter category for searching similar posts.';
$language['category_notfound']			= 'No matching posts for this category.';
$language['category_recache']			= 'Recache';
$language['module_info_top']			= 'Module information';
$language['module_loaded']				= 'Module Loaded:';
$language['module_info']				= 'Module information:';
$language['info_top']					= 'System information';
$language['info_disabled']				= 'Disabled';
$language['info_enabled']				= 'Enabled';
$language['info_functional']			= 'Functional';
$language['info_nonfunctional']			= 'Non functional';
$language['info_basic']					= 'Basic settings';
$language['info_basic_ver']				= 'Program version';
$language['info_basic_pio']				= 'PIO library backend and version';
$language['info_basic_threadsperpage']	= 'Threads per page';
$language['info_basic_threads']			= '';
$language['info_basic_postsperpage']	= 'Replies to show in index';
$language['info_basic_posts']			= '';
$language['info_basic_postsinthread']	= 'Posts per page in Reply mode';
$language['info_basic_posts_showall']	= '(Show all:0)';
$language['info_basic_bumpposts']		= 'Do not bump post if reply is more than';
$language['info_basic_bumphours']		= 'Thread bumping hours';
$language['info_basic_hours']			= 'hour(s)';
$language['info_basic_0disable']		= '(Disable:0)';
$language['info_basic_urllinking']		= 'URL Auto Linking';
$language['info_0no1yes']				= '(Yes:1 No:0)';
$language['info_basic_com_limit']		= 'Maximum size of comments';
$language['info_basic_com_after']		= ' Bytes';
$language['info_basic_anonpost']		= 'Anonymous posting';
$language['info_basic_anonpost_opt']	= '(Force anonymous:2 Yes:1 No:0)';
$language['info_basic_del_incomplete']	= 'Delete incomplete images';
$language['info_basic_use_sample']		= 'Use thumbnails (Quality: %1$s)';
$language['info_0notuse1use']			= '(Use:1 Not used:0)';
$language['info_basic_use_sample_func']	= '+ Thumbnails generation';
$language['info_basic_useblock']		= 'IP blocking';
$language['info_0disable1enable']		= '(Enable:1 Disable:0)';
$language['info_basic_showid']			= 'Show ID';
$language['info_basic_showid_after']	= '(force show:2 selective show:1 do not show:0)';
$language['info_basic_cr_limit']		= 'Comment row limit';
$language['info_basic_cr_after']		= ' Row(s) (unlimited:0)';
$language['info_basic_timezone']		= 'Time zone';
$language['info_basic_threadcount']		= 'Total threads count';
$language['info_basic_theme']			= 'Theme';
$language['info_dsusage_top']			= 'Data source usage';
$language['info_dsusage_max']			= 'Maximum size';
$language['info_dsusage_usage']			= 'Usage';
$language['info_dsusage_count']			= 'Current usage';
$language['info_fileusage_top']			= 'Storage limit of images:';
$language['info_fileusage_limit']		= 'Maximum size';
$language['info_fileusage_count']		= 'Current usage';
$language['info_fileusage_unlimited']	= 'Unlimited';
$language['info_server_top']			= 'Server information';
$language['info_server_gd']				= 'GD library ';
$language['init_permerror']				= 'No write permission in root directory. Please modify permission settings.<br>';
$language['action_main_notsupport']		= 'Backend does not support this operation.';
$language['action_main_optimize']		= 'Optimization ';
$language['action_main_check']			= 'Check ';
$language['action_main_repair']			= 'Repair ';
$language['action_main_export']			= 'Export ';
$language['action_main_success']		= 'success!';
$language['action_main_failed']			= 'failed!';

// lib_common.php
$language['head_home']					= 'Home';
$language['head_catalog']				= 'Catalog';
$language['head_search']				= 'Search';
$language['head_info']					= 'Info';
$language['head_admin']					= 'Admin';
$language['head_refresh']				= 'Return';
$language['form_top']					= 'Posting mode: Reply';
$language['form_showpostform']			= 'Post';
$language['form_hidepostform']			= 'Hide form';
$language['form_name']					= 'Name';
$language['form_email']					= 'E-mail';
$language['form_email_placeholder']		= 'optional, public';
$language['form_topic']					= 'Subject';
$language['form_tag']				    = 'Tag';
$language['form_submit_btn']			= 'Submit';
$language['form_submit_reply']			= 'Post';
$language['form_submit_new_thread']		= 'New thread';
$language['form_comment']				= 'Comment';
$language['form_attechment']			= 'File';
$language['form_noattechment']			= 'No Image';
$language['form_contpost']				= 'Continuous';
$language['form_category']				= 'Category';
$language['form_category_notice']		= ' (Use , to separate)';
$language['form_delete_password']		= 'Password';
$language['form_delete_password_notice']= ' (for deletion)';
$language['form_notice']				= '<li>Allowed file types are: %1$s</li><li>Maximum file size allowed is %2$s KB.</li><li>Images greater than %3$s * %4$s pixels will be thumbnailed.</li>';
$language['form_notice_storage_limit']	= '<li>Current storage usage: %1$s KB / %2$s KB</li>';
$language['form_notice_noscript']		= '*** You disabled JavaScript, but this won\'t affect you when browsing and posting.';
$language['error_back']					= 'Back';
$language['ip_banned']					= 'Listed in IP/Hostname Blacklist';
$language['ip_dnsbl_banned']			= 'Listed in DNSBL(%1$s) Blacklist';

/* modules */
// onlineCounter
$language['online_counter_text']        = '%1$s unique %2$s in the last %3$s %4$s (including lurkers)';
$language['online_counter_user_singular'] = 'user';
$language['online_counter_user_multiple'] = 'users';
$language['online_counter_minute_singular'] = 'minute';
$language['online_counter_minute_multiple'] = 'minutes';
// search
$language['no_search_field'] = "No target search field was selected!";
$language['no_search_method'] = "No search method was selected!";
// displayIp
$language['posts_itt_display_ip'] = "Posts in this thread will display IP addresses.";
// countryFlags
$language['posts_itt_display_flag'] = "Posts in this thread will display country flags.";

// proxyCheck
$language['proxy_check_tor'] = 'Tor exit node';
$language['proxy_check_vpn'] = 'VPN or datacenter address';
$language['proxy_check_bare'] = 'Bare connection';
$language['proxy_check_unknown'] = 'Not checked (proxy lists were not loaded)';

// mainscript.js // regist_withoutcomment,regist_upload_notsupport,js_convert_sakura
$language['js_convert_sakura']			= 'Big5 sakura Japanese characters detected, please try to convert to standard one.';

$language['attachment_not_found']        = 'Attachment not found!';
$language['no_attachment_ever']         = 'There was no attachment on this post in the first place!';
$language['blanket_error'] = "There has been an error. (;´Д`)";
$language['comment_too_long'] = "Comment too long, view post %s to see the full comment.";
$language['post_not_found'] = "Post not found!";
$language['mode_not_found'] = "No such page.";
$language['module_route_not_found'] = "Module route not found!";
$language['anti_spam_message'] = "Your post was caught by anti-spam rules. Contact staff if you think it was a mistake.";
$language['anti_spam_check_failed'] = "Your post could not be checked by the anti-spam filter. Try rewording it, or contact staff if this keeps happening.";
$language['anti_spam_pattern_too_slow'] = "The regex pattern backtracks too much on ordinary text. Avoid nested repeats such as (\\w+\\s?)+.";
$language['thread_not_found_for_deletion'] = "Thread not found for deleted post preview!";
$language['deleted_post_not_found'] = "Deletion entry not found!";
$language['post_singular'] = 'post';
$language['post_multiple'] = 'posts';
$language['poster_hash_count'] = 'There\'s %1$s %2$s by this ID.';
$language['score_pre_text'] = 'Score: %1$s';
$language['view_posts_by_user'] = 'View posts by user';
$language['view_posts_no_cookies'] = 'no cookies';
$language['view_posts_by_browser'] = 'View posts from this browser';
$language['config_label_RECORD_POST_BROWSER'] = 'Record which browser made each post';
$language['config_desc_RECORD_POST_BROWSER'] = 'Stores a short label for the posting browser, so staff can tell apart people sharing one address. Off, new posts record nothing; posts already recorded keep their label and bans already tied to a browser go on working.';
$language['leave_note'] = 'Leave a note';
$language['note_visibility_description'] = 'This note is only visible to other staff';
$language['note_title_text'] = 'This is a note';
$language['edit_note'] = 'Edit note';
$language['delete_note'] = 'Delete note';
$language['note_no_permission'] = 'You do not have permission to modify this note.';
$language['note_not_found'] = 'Note not found!';

// host notes
$language['leave_host_note'] = 'Leave a host note';
$language['add_host_note'] = 'Add host note';
$language['edit_host_note'] = 'Edit host note';
$language['delete_host_note'] = 'Delete host note';
$language['host_notes_header'] = 'Host notes';
$language['host_note_title_text'] = 'This is a note on the poster\'s host';
$language['host_note_visibility_description'] = 'This note is only visible to other staff, and shows on every post from this host';
$language['host_notes_panel_title'] = 'Host notes for %s (%d)';
$language['host_notes_none'] = 'No notes on this host.';
$language['host_note_no_permission'] = 'You do not have permission to modify this host note.';
$language['host_note_not_found'] = 'Host note not found!';
$language['host_note_no_host'] = 'No host to leave a note on.';
$language['host_note_form_title'] = 'Leave a note';
$language['host_note_edit_form_title'] = 'Edit note';
$language['host_note_form_target'] = 'Target';
$language['host_note_form_target_host'] = 'Host';
$language['host_note_form_target_browser'] = 'Browser';
$language['host_note_form_note'] = 'Note';
$language['host_note_form_submit'] = 'Save note';
$language['host_note_target_description'] = 'What the note follows. Both are taken from the post you opened this from.';
$language['host_note_no_browser_target'] = 'That post kept no browser token.';
$language['host_note_bad_host'] = 'That is not a valid address or range.';
$language['add_browser_note'] = 'Add browser note';
$language['browser_notes_header'] = 'Browser notes';
$language['browser_notes_panel_title'] = 'Browser notes for %s (%d)';
$language['browser_note_visibility_description'] = 'This note is only visible to other staff, and shows on every post from this browser';
$language['browser_note_bad_hash'] = 'That is not a valid browser token.';
$language['edit_post'] = 'Edit post';

// Editing your own post with its password (module/edit's reader half)
$language['edit_own_post'] = 'Edit';
$language['edit_own_post_title'] = 'Edit this post using the password you posted it with';
$language['edit_own_form_title'] = 'Edit post';
$language['edit_own_password'] = 'Password';
$language['edit_own_password_hint'] = 'The password you set when you made the post. Leave blank to use the one saved in this browser.';
$language['edit_own_submit'] = 'Save';
$language['edit_own_wrongpassword'] = 'No such post or wrong password.';
$language['edit_own_timeexceeded'] = 'This post is too old to edit.';
$language['edit_own_disabled'] = 'Editing your own posts is not available on this board.';
$language['edit_own_notplaintext'] = 'This post is too old to be edited.';
$language['edit_raw_html_role'] = 'This post\'s comment is raw HTML; only staff who may post raw HTML can edit it.';
$language['edit_attachments'] = 'Attachments';
$language['edit_attachments_description'] = 'Tick a file to drop it. Dropped files go to the deleted posts viewer, not the bin.';
$language['edit_attachments_none'] = 'This post has no attachments.';
$language['edit_attachment_toomany'] = 'This board allows at most %d attachments on a post.';
$language['edit_attachment_op_required'] = 'A thread on this board has to keep an attachment.';
$language['edit_attachment_timeexceeded'] = 'This post is too old to change its attachments.';
$language['view_post_revisions'] = 'Edit history';
$language['post_revisions_title'] = 'Edit history for post No.%s';
$language['post_revisions_none'] = 'This post has never been edited.';
$language['post_revision_heading'] = 'Revision #%d';
$language['post_revision_by_poster'] = 'the poster';
$language['post_revision_by'] = 'Edited by %s';
$language['post_revision_posted_by'] = 'Posted by %s';
$language['post_revision_by_staff'] = 'staff';
$language['post_revision_current'] = 'current';
$language['post_revision_restore'] = 'Restore';
$language['post_revision_restore_title'] = 'Put these values back on the post';
$language['post_revision_restored'] = 'Restored post No.%s from its edit history.';
$language['post_revision_not_found'] = 'No such revision.';
$language['post_revision_no_permission'] = 'You do not have permission to restore a revision.';
$language['post_revision_unchanged'] = '(unchanged)';
$language['post_edited_by_poster'] = 'Edited on %s by user.';
$language['post_edited_by_staff'] = 'Edited on %s by staff.';
$language['post_edited_view'] = 'View';
$language['post_history_unavailable'] = 'This post\'s edit history is not public.';
$language['post_revision_empty'] = '(empty)';
$language['self_serve_banner_suggest'] = 'Want your banner here? Click here to submit yours!';
$language['self_serve_board_banner_suggest'] = 'Submit board banners here.';

// DEPRECATED: pm_contacts_section_title, pm_view_thread_page_title, pm_contact_view_no_messages,
// contact_not_selected, pm_no_message, pm_contact_self, pm_compose_title, pm_new_message, pm_no_contacts

$language['private_message_top_bar'] = 'PMs';
$language['pm_recipient_and_message_required'] = 'Recipient and message are required!';
$language['pm_invalid_recipient'] = 'Invalid recipient tripcode!';
$language['pm_main_title'] = 'Private messaging system';
$language['pm_inbox_page_title'] = 'Private message inbox';
$language['pm_login_page_title'] = 'Private message login';
$language['pm_login_required'] = 'You must be logged in to use the private messaging system!';
$language['pm_login_description'] = 'Enter your tripcode to access your private messages.';
$language['pm_tripcode_login_hash_note'] = 'Include the \'#\' followed by your tripcode password. Use two \'#\' (##) for secure tripcodes.';
$language['pm_tripcode_login_label'] = 'Tripcode';
$language['pm_invalid_tripcode'] = 'Invalid tripcode input!';
$language['pm_input_too_long'] = 'That input is too long.';
$language['pm_no_conversation'] = 'No conversation found with this user.';
$language['pm_no_messages'] = 'No messages yet.';
$language['pm_message_not_found'] = 'Message not found.';
$language['pm_name_label'] = 'Name';
$language['pm_subject_label'] = 'Subject';
$language['pm_body_label'] = 'Message';
$language['pm_send_btn'] = 'Send';
$language['pm_recipient_label'] = 'Recipient';
$language['pm_recipient_placeholder'] = '◆tripcode or ★tripcode';
$language['pm_post_button_title'] = 'Send a private message to this tripcode';
$language['pm_logged_in_as'] = 'Logged in as %s';
$language['pm_send_limit_reached'] = 'You are sending private messages too quickly. Wait a few minutes and try again.';
$language['pm_logout_btn'] = 'Logout';
$language['pm_direction_sent'] = 'To';
$language['pm_direction_received'] = 'From';
$language['pm_view_label'] = 'View';
$language['pm_table_select'] = 'Select';
$language['pm_table_from'] = 'From/To';
$language['pm_table_subject'] = 'Subject';
$language['pm_table_preview'] = 'Preview';
$language['pm_table_date'] = 'Date';
$language['pm_delete_btn'] = 'Delete selected';
$language['pm_back_to_inbox'] = 'Back to inbox';
$language['pm_from_label'] = 'From';
$language['pm_to_label'] = 'To';
$language['pm_date_label'] = 'Date';
$language['pm_disclaimer_text'] = "※ Messages are <b>not</b> encrypted and are stored in plain text. It's recommended to avoid sharing sensitive information like passwords.";
$language['pm_reply_label'] = 'Reply';
$language['pm_user_banned'] = 'You are banned from using the private messaging system.';
$language['pm_admin_title'] = 'Private Message Administration';
$language['admin_nav_pm_title'] = 'Manage private messages';
$language['admin_nav_pm'] = 'PMs';
$language['pm_admin_th_select'] = 'Select';
$language['pm_admin_th_sender'] = 'Sender';
$language['pm_admin_th_recipient'] = 'Recipient';
$language['pm_admin_th_subject'] = 'Subject';
$language['pm_admin_th_body'] = 'Body';
$language['pm_admin_th_ip'] = 'IP Address';
$language['pm_admin_th_date'] = 'Date';
$language['pm_admin_delete_btn'] = 'Delete selected';
$language['pm_admin_ban_btn'] = 'Ban selected IPs';
$language['pm_admin_no_messages'] = 'No private messages found.';
$language['pm_admin_back'] = 'Back to messages';
$language['pm_notification_title'] = 'New private messages';
$language['pm_notification_body'] = 'You have %d unread message(s).';

$language['admin_nav_capcodes_title'] = 'Manage user capcodes and view staff capcodes';
// mass moderation window (post checkboxes)
$language['mass_moderate_open'] = 'Moderate';
$language['mass_moderate_title'] = 'Moderate selected';
$language['mass_moderate_status'] = '%1$s posts selected, %2$s threads';
$language['mass_moderate_apply'] = 'Apply';
$language['mass_moderate_back'] = 'Back';
$language['mass_moderate_none_selected'] = 'No posts are selected.';
$language['mass_moderate_no_threads'] = 'That action needs threads to be selected.';
// {action} and {count} are filled in by massModerate.js, so they are not sprintf placeholders:
// _T() runs the string through sprintf, which would demand the arguments here.
$language['mass_moderate_confirm'] = 'Apply "{action}" to {count} selected posts?';
$language['mass_moderate_confirm_purge'] = 'Apply "{action}" to {count} selected posts? They are purged straight away and cannot be restored.';
$language['delete_purge_no_permission'] = 'You do not have permission to purge posts.';
$language['mass_moderate_done'] = '{action}: {count} done';
$language['mass_moderate_failed'] = 'Mass action failed.';

$language['admin_nav_capcodes'] = 'Capcodes';
$language['admin_nav_blotter_title'] = 'Manage blotter';
$language['admin_nav_blotter'] = 'Blotter';
$language['admin_nav_sidenav_title'] = 'Manage side navigation';
$language['admin_nav_sidenav'] = 'Side nav';
$language['sidenav_title'] = 'Side navigation';
$language['sidenav_hide'] = 'Hide nav';
$language['sidenav_dirs'] = 'Toggle board directories';
$language['sidenav_overboard'] = 'Overboard';
$language['sidenav_style'] = 'Style:';
$language['sidenav_empty_field'] = 'Titles, labels and URLs cannot be empty.';
$language['sidenav_invalid_url'] = 'Link URLs must be relative or use http(s), irc(s) or mailto.';
$language['sidenav_invalid_group'] = 'Pick a links group for the link.';
$language['sidenav_invalid_layout'] = 'The submitted side nav layout could not be read.';
$language['admin_nav_global_message_title'] = 'Manage global message';
$language['admin_nav_global_message'] = 'Global message';
$language['admin_nav_lockdown'] = 'Lock-down';
$language['admin_nav_lockdown_title'] = 'Lock the board to returning posters';
$language['lockdown_heading'] = 'Board lock-down';
$language['lockdown_description'] = 'While on, only people who posted on this board before the lock-down began can post. They are recognised by their browser token, or by IP address when that finds nothing. Staff are never blocked.';
$language['lockdown_status_off'] = 'Lock-down is off.';
$language['lockdown_status_on'] = 'Lock-down is on since %1$s (started by %2$s).';
$language['lockdown_status_timed'] = 'Lock-down is on since %1$s (started by %2$s) and ends by itself at %3$s.';
$language['lockdown_unknown_staff'] = 'unknown';
$language['lockdown_start'] = 'Start lock-down';
$language['lockdown_end'] = 'End lock-down';
$language['lockdown_blocked'] = 'Posting is not available for you right now';
$language['lockdown_write_failed'] = 'Could not write the lock-down marker to the board\'s storage directory.';
$language['antiflood_too_fast'] = 'You are posting too fast. Please wait a moment and try again.';
$language['antiflood_thread_too_fast'] = 'A thread was started here moments ago. Please wait a moment before starting another.';
$language['antiflood_burst_mute_reason'] = 'Automatic mute: too many posts in a short time.';
$language['antiflood_surge_lock_by'] = 'automatic surge protection';
$language['admin_nav_deleted_posts_title'] = 'View deleted posts';
$language['admin_nav_deleted_posts'] = 'Deleted posts';
$language['admin_nav_recent_posts_title'] = 'The newest posts from every board, as posts';
$language['admin_nav_recent_posts'] = 'Recent posts';
$language['admin_nav_rebuild_title'] = 'Rebuild tools';
$language['admin_nav_rebuild'] = 'Rebuild board';
$language['admin_nav_accounts_title'] = 'Manage user accounts and permissions';
$language['admin_nav_accounts'] = 'Accounts';
$language['admin_nav_ban_title'] = 'Manage bans and warnings';
$language['admin_nav_ban'] = 'Bans';
$language['admin_nav_anti_spam_title'] = 'Manage anti-spam settings';
$language['admin_nav_anti_spam'] = 'Anti-Spam';
$language['admin_nav_posts_title'] = 'Manage posts';
$language['admin_nav_posts'] = 'Posts';
$language['admin_nav_boards_title'] = 'Manage boards';
$language['admin_nav_boards'] = 'Boards';
$language['admin_nav_global_config_title'] = 'Edit the configuration applied to every board';
$language['admin_nav_global_config'] = 'Global config';
$language['config_saved'] = 'Configuration edited.';
$language['config_no_changes'] = 'No changes to save.';
$language['config_save_failed'] = 'Could not save the configuration.';
$language['config_confirm_save'] = 'Save these changes?';
$language['config_confirm_apply'] = 'Confirm';
$language['config_confirm_cancel'] = 'Cancel';
$language['config_confirm_col_setting'] = 'Setting';
$language['config_confirm_col_from'] = 'Current';
$language['config_confirm_col_to'] = 'New';
$language['config_confirm_empty_value'] = '(empty)';
// {count} is substituted by the editor's JS - not a sprintf placeholder (see config_confirm_more).
$language['config_confirm_entries'] = '{count} entries';
$language['config_confirm_entries_unchanged'] = '{count} entries, none changed';
$language['config_discard'] = 'Discard changes';
// {count} is substituted by the editor's JS - not a sprintf placeholder (see config_confirm_more).
$language['config_discard_confirm'] = 'Discard your unsaved changes to {count} setting(s)? The saved configuration is not touched.';
$language['config_discarded'] = 'Unsaved changes discarded.';
$language['config_nav_heading'] = 'Sections';
$language['config_nav_toggle'] = 'Show the modules in this section';
// {count} is substituted by the editor's JS, so it must not be a sprintf placeholder: _T() runs
// every string through sprintf, and a bare %s here would throw when translated with no arguments.
$language['config_confirm_more'] = '...and {count} more.';
$language['admin_nav_action_log_title'] = 'View staff action log';
$language['admin_nav_action_log'] = 'Action log';
$language['admin_nav_rebuild_multiple_title'] = 'Rebuild multiple boards';
$language['admin_nav_rebuild_multiple'] = 'Rebuild multiple';
$language['admin_nav_live_frontend'] = 'Live frontend';
$language['admin_nav_return'] = 'Return';

// fileBan module
$language['file_ban_blocked'] = 'Upload failed.<br> File not allowed. (%s)';
$language['file_ban_btn_title'] = 'Ban this file hash';
$language['file_ban_bd_btn_title'] = 'Ban file hash and delete';
$language['file_ban_invalid_action'] = 'Invalid file ban action.';
$language['file_ban_invalid_hash'] = 'Invalid MD5 hash provided.';
$language['file_ban_add_title'] = 'Add file ban';
$language['file_ban_hash_label'] = 'MD5 hash';
$language['file_ban_added_by_label'] = 'Added by';
$language['file_ban_date_label'] = 'Date';
$language['file_ban_delete_label'] = 'Delete';
$language['file_ban_index_title'] = 'Banned files';
$language['file_ban_no_entries'] = 'No banned files.';
$language['admin_nav_file_ban_title'] = 'Manage banned files';
$language['admin_nav_file_ban'] = 'File bans';

// perceptualBan module
$language['perceptual_ban_btn_title'] = 'Perceptually ban this file';
$language['perceptual_ban_bd_btn_title'] = 'Perceptually ban file and delete';
$language['perceptual_ban_invalid_action'] = 'Invalid perceptual ban action.';
$language['perceptual_ban_invalid_hash'] = 'Invalid perceptual hash provided. Must be 16 hex characters.';
$language['perceptual_ban_no_file'] = 'No file specified.';
$language['perceptual_ban_file_missing'] = 'File not found on disk.';
$language['perceptual_ban_hash_failed'] = 'Failed to compute perceptual hash for this file.';
$language['perceptual_ban_add_title'] = 'Add perceptual file ban';
$language['perceptual_ban_hash_label'] = 'pHash (hex)';
$language['perceptual_ban_added_by_label'] = 'Added by';
$language['perceptual_ban_date_label'] = 'Date';
$language['perceptual_ban_delete_label'] = 'Delete';
$language['perceptual_ban_threshold_label'] = 'Hamming distance threshold';
$language['perceptual_ban_index_title'] = 'Perceptually banned files';
$language['perceptual_ban_no_entries'] = 'No perceptually banned files.';
$language['admin_nav_perceptual_ban_title'] = 'Manage perceptual file bans';
$language['admin_nav_perceptual_ban'] = 'Perceptual bans';

// postApi module
$language['post_api_link']                    = 'Post API';
$language['post_api_title']                   = 'Post API guide';
$language['post_api_fetching']                = 'Fetching...';
$language['post_api_description']             = 'Kokonotsuba provides a read-only API for fetching post data. You can fetch data from individual posts or whole threads.';
$language['post_api_get_single_post']         = 'Get a single post';
$language['post_api_returns_json_post']       = 'Returns JSON with the post data and rendered HTML';
$language['post_api_parameters']              = 'Parameters';
$language['post_api_th_parameter']            = 'Parameter';
$language['post_api_th_type']                 = 'Type';
$language['post_api_th_description']          = 'Description';
$language['post_api_th_field']                = 'Field';
$language['post_api_post_uid_desc']           = 'The unique ID of the post';
$language['post_api_response_fields']         = 'Response fields';
$language['post_api_field_post_uid']          = 'Post unique ID';
$language['post_api_field_timestamp']         = 'Post timestamp';
$language['post_api_field_name']              = 'Poster name';
$language['post_api_field_tripcode']          = 'Tripcode (formatted)';
$language['post_api_field_secure_tripcode']   = 'Secure tripcode';
$language['post_api_field_capcode']           = 'Staff capcode';
$language['post_api_field_email']             = 'Email field';
$language['post_api_field_subject']           = 'Post subject';
$language['post_api_field_comment']           = 'Raw comment text';
$language['post_api_field_parent_thread_uid'] = 'UID of the parent thread';
$language['post_api_field_parent_post_number'] = 'Post number of the thread OP';
$language['post_api_field_html']              = 'Fully rendered post HTML';
$language['post_api_get_thread_posts']        = 'Get posts from a thread (paginated)';
$language['post_api_returns_json_thread']     = 'Returns JSON with a page of posts from the specified thread. The OP is always included on every page.';
$language['post_api_thread_uid_desc']         = 'The unique ID of the thread';
$language['post_api_page_param_desc']         = 'Page number (0-based, optional, defaults to 0)';
$language['post_api_response']                = 'Response';
$language['post_api_thread_response_desc']    = 'Returns an object with <code>thread_uid</code>, <code>page</code>, <code>post_count</code>, and <code>posts</code> (array of post objects with the same fields as the single post endpoint).';
$language['post_api_get_thread_list']         = 'Get thread list (paginated)';
$language['post_api_board_uid_desc']          = 'The numeric board UID (optional, defaults to the current board)';
$language['post_api_returns_json_thread_list'] = 'Returns a paginated list of thread UIDs for the board, sorted by creation time (newest first).';
$language['post_api_thread_list_response_desc'] = 'Returns an object with <code>page</code>, <code>threads_per_page</code>, <code>thread_count</code>, and <code>threads</code> (array of thread objects).';
$language['post_api_thread_list_field_thread_uid'] = 'Unique ID of the thread';
$language['post_api_thread_list_field_subject']    = 'Subject of the opening post';
$language['post_api_thread_list_field_last_bump_time'] = 'Timestamp of the last bump';
$language['post_api_thread_list_field_created_time'] = 'Timestamp of when the thread was created';
$language['post_api_thread_list_field_post_count'] = 'Total number of posts in the thread';
$language['post_api_get_quote_source']        = 'Find the source of a text quote';
$language['post_api_returns_json_quote_source'] = 'Returns the nearest earlier post of the thread that a ">text", ">file.jpg" or ">No.123" quote refers to, in the same shape as a single post. Responds 404 when nothing matches.';
$language['post_api_before_uid_desc']         = 'The post_uid of the quoting post. Only posts before it are searched';
$language['post_api_quote_text_desc']         = 'The quoted text without its leading ">", at most %d characters. A number is looked up as a post number, and a name with an extension also matches attachment file names';
$language['post_api_quote_quoted_desc']       = 'Set to 1 for a ">>text" quote of a quote, which only matches posts that quote something themselves';
$language['post_api_example_response'] = 'Example response';
$language['post_api_example_error'] = 'A post that does not exist answers 404 with the message as a JSON string:';
$language['post_api_example_quote_miss'] = 'The same object as a single post. When no earlier post matches, it answers 404 with "Post not found!".';

// banner module
$language['banner_no_file'] = 'No file uploaded.';
$language['banner_invalid_link'] = 'Invalid destination link URL.';
$language['banner_flood'] = 'Please wait %1$s seconds before submitting another banner.';
$language['banner_upload_failed'] = 'File upload failed.';
$language['banner_invalid_upload'] = 'Invalid file upload.';
$language['banner_invalid_extension'] = 'Only PNG, JPG, JPEG, and GIF files are allowed.';
$language['banner_invalid_image'] = 'The file does not appear to be a valid image.';
$language['banner_ext_mime_mismatch'] = 'File extension does not match its content type.';
$language['banner_save_failed'] = 'Failed to save uploaded file.';
$language['banner_mkdir_failed'] = 'Failed to create banner storage directory.';
$language['banner_invalid_dimensions'] = 'Banner images must be exactly %1$sx%2$s pixels.';
$language['banner_submit_success'] = 'This banner has been submitted and is awaiting approval by staff!';
$language['banner_req_dimensions'] = 'Images must be exactly %1$sx%2$s pixels.';
$language['banner_req_filetypes'] = 'Accepted file types: PNG, JPG, GIF.';
$language['banner_req_filesize'] = 'Maximum file size: %1$sKB.';
$language['banner_file_too_large'] = 'File size exceeds the maximum allowed size of %1$sKB.';
$language['banner_submit_heading'] = 'Submit a banner';
$language['banner_submissions_disabled'] = 'Banner submissions are not being accepted.';
$language['banner_submit_button'] = 'Submit banner';
$language['banner_upload_heading'] = 'Upload banner (Auto-Approved)';
$language['banner_upload_button'] = 'Upload banner';
$language['banner_preset_ad'] = 'Banner ad';
$language['banner_preset_board'] = 'Board banner';
$language['banner_preset_all'] = 'All banners';
$language['banner_alert_label'] = 'Banners';
$language['banner_alert_title'] = 'Submitted banners awaiting approval';

// staffNav module
$language['staffnav_title'] = 'Staff navigation';
// Who the bar says you are signed in as: name, then role.
$language['staffnav_user'] = '%1$s (%2$s)';
// Drop-up names. A module names one of these keys (bare, e.g. 'bans') when it registers its nav
// link; an unknown key falls back to showing itself.
$language['staffnav_group_bans'] = 'Bans & spam';
$language['staffnav_group_content'] = 'Content';
$language['staffnav_group_files'] = 'File bans';
$language['staffnav_group_frontPage'] = 'Front page';
$language['staffnav_group_rebuilding'] = 'Rebuilding';
$language['staffnav_group_tools'] = 'Tools';

// staffAlerts module
$language['staffalerts_title'] = 'Alerts';
$language['staffalerts_unread_title'] = 'Entries you have not read yet';

$language['quick_reply_link'] = 'Quick reply';

// threadWatcher module
$language['thread_watch_link'] = 'Watcher';
$language['thread_watch_label'] = 'Watch thread';
$language['thread_unwatch_label'] = 'Unwatch thread';
$language['thread_watch_empty'] = 'No watched threads.';
$language['thread_watch_unwatch_title'] = 'Unwatch';
$language['thread_watch_mark_read_title'] = 'Mark as read';
$language['thread_watch_closed_title'] = 'This thread can no longer be replied to';
$language['thread_watch_mark_all_read_title'] = 'Mark all as read';
$language['thread_watch_clear_all_title'] = 'Clear all watched threads';
$language['thread_watch_refresh_title'] = 'Refresh';
$language['thread_watch_updated_label'] = 'Updated:';

$language['soudane_vote_own_post'] = 'You cannot vote on your own post';
$language['soudane_no_post_ids_provided'] = 'No post IDs provided.';
$language['soudane_invalid_type'] = 'Invalid vote type.';

// anonIp module
$language['admin_nav_anon_ip_title']  = 'Anonymize stored IP addresses';
$language['admin_nav_anon_ip']        = 'Anonymize IPs';

$language['admin_nav_thread_cache_title'] = 'Thread cache statistics and maintenance';
$language['admin_nav_thread_cache']       = 'Thread cache';
$language['thread_cache_title']           = 'Thread cache';
$language['thread_cache_intro']           = 'Rendered threads stored for anonymous readers. Hits are counted on live pages only: a static index.html served straight by the web server never reaches PHP.';
$language['thread_cache_summary']         = 'Boards';
$language['thread_cache_col_board']       = 'Board';
$language['thread_cache_col_files']       = 'Fragments';
$language['thread_cache_col_threads']     = 'Threads cached';
$language['thread_cache_col_size']        = 'Size';
$language['thread_cache_col_index']       = 'Index';
$language['thread_cache_col_thread']      = 'Thread pages';
$language['thread_cache_col_overboard']   = 'Overboard';
$language['thread_cache_col_hits']        = 'Hits';
$language['thread_cache_col_misses']      = 'Misses';
$language['thread_cache_col_hit_rate']    = 'Hit rate';
$language['thread_cache_col_oldest']      = 'Oldest fragment';
$language['thread_cache_col_last_hit']    = 'Last hit';
$language['thread_cache_col_thread_no']   = 'Thread';
$language['thread_cache_col_cached']      = 'Cached now';
$language['thread_cache_total']           = 'All boards';
$language['thread_cache_off']             = 'cache off';
$language['thread_cache_yes']             = 'Yes';
$language['thread_cache_no']              = 'No';
$language['thread_cache_actions']         = 'Maintenance';
$language['thread_cache_actions_desc']    = 'Clearing drops every stored fragment, and readers redraw them as they visit. Regenerating current caches redraws exactly the fragments stored now. Regenerating all threads draws the index preview, every page and the overboard preview of every thread, which can take a while on a large board.';
$language['thread_cache_scope_label']     = 'Boards';
$language['thread_cache_scope_all']       = 'All boards';
$language['thread_cache_btn_clear']       = 'Clear caches';
$language['thread_cache_btn_current']     = 'Regenerate current caches';
$language['thread_cache_btn_all']         = 'Regenerate caches for all threads';
$language['thread_cache_confirm_clear']   = 'Drop every cached thread on the chosen boards?';
$language['thread_cache_most_hit']        = 'Most hit threads';
$language['thread_cache_most_hit_desc']   = 'All-time counts, every variant of a thread together.';
$language['thread_cache_no_hits']         = 'No hits counted yet.';
$language['thread_cache_dispatched']      = 'Job started. Reload the page once it finishes to see the new figures.';
$language['thread_cache_dispatch_failed'] = 'Could not start the job.';
$language['thread_cache_invalid']         = 'Unknown action or board.';
$language['thread_cache_pending']         = 'Waiting for the job to start...';
$language['thread_cache_progress_threads'] = 'Working: %s of %s threads (%s)';
$language['thread_cache_progress_boards'] = 'Working: %s of %s boards (%s)';
$language['thread_cache_completed']       = 'Done.';
$language['thread_cache_failed']          = 'The job failed.';
$language['anon_ip_title']            = 'Anonymize IP Addresses';
$language['anon_ip_warning']          = 'This replaces every stored IP address older than the selected time frame with a salted hash, in:';
$language['anon_ip_warning_undo']     = 'It cannot be undone.';
$language['anon_ip_target_posts']     = 'posts';
$language['anon_ip_target_reports']   = 'reports';
$language['anon_ip_target_pms']       = 'private messages';
$language['anon_ip_target_soudane']   = 'soudane votes';
$language['anon_ip_target_appeals']   = 'ban appeals';
$language['anon_ip_target_banners']   = 'banner submissions';
$language['anon_ip_target_logins']    = 'failed logins';
$language['anon_ip_target_actionlog'] = 'the action log';
$language['anon_ip_target_bans']      = 'the patterns of bans that have already lapsed';
$language['anon_ip_select_label']     = 'Anonymize records older than:';
$language['anon_ip_1_year']           = '1 year';
$language['anon_ip_1_month']          = '1 month';
$language['anon_ip_1_week']           = '1 week';
$language['anon_ip_24_hours']         = '24 hours';
$language['anon_ip_now']              = 'Everything (now)';
$language['anon_ip_submit']           = 'Anonymize';
$language['anon_ip_success']          = '%d IP address(es) have been anonymized.';
$language['anon_ip_dispatched']       = 'Anonymization job queued. You will be notified when it completes.';
$language['anon_ip_completed']        = 'IP anonymization completed successfully.';
$language['anon_ip_dispatch_failed']  = 'Failed to start anonymization job. Please try again.';
$language['anon_ip_invalid_request']  = 'Invalid anonymization request.';
$language['anon_ip_never_run']        = 'The anonymizer has not run yet.';
$language['anon_ip_last_run']         = 'Last run %s (%s), %d record(s) anonymized.';
$language['anon_ip_last_run_unfinished'] = 'Last run %s (%s), still running or interrupted.';
$language['anon_ip_source_manual']    = 'by hand';
$language['anon_ip_source_scheduled'] = 'on schedule';
$language['anon_ip_schedule_off']     = 'No automatic runs are scheduled.';
$language['anon_ip_schedule_on']      = 'Runs automatically every %d day(s), in the background, over every record still holding an address.';
$language['anon_ip_schedule_heading'] = 'Automatic runs';
$language['anon_ip_schedule_every_label'] = 'Run every (days)';
$language['anon_ip_schedule_every_desc'] = 'How often the anonymizer runs. 0 turns automatic runs off, leaving only the button above.';
$language['anon_ip_schedule_submit'] = 'Save schedule';
$language['anon_ip_schedule_saved'] = 'Schedule saved.';

$language['config_label_modules.anonIp.AUTO_ANONYMIZE_DAYS'] = 'Anonymize automatically every (days)';
$language['config_desc_modules.anonIp.AUTO_ANONYMIZE_DAYS'] = 'How often the anonymizer runs on its own, in days, over every record regardless of age. 0 turns automatic runs off and leaves it to the button on the anonymizer page. The run is a background task, so nothing waits on it. There is no cron: the interval is checked when a post is made and when staff open the anonymizer page, so a board with no traffic and nobody looking in does not run.';

// postStats module
$language['poststats_link']             = 'Stats';
$language['poststats_title']            = 'Statistics';
$language['poststats_note']             = 'Counted using post numbers per day.';
$language['poststats_sitewide']         = 'Site-wide';
$language['poststats_generating']       = 'Being worked out in the background. Reload in a moment.';
$language['poststats_empty']            = 'No posts yet.';
// Stands in for a figure a board has no value for yet.
$language['poststats_none']             = '—';
// Chart captions. %s is the board the chart covers.
$language['poststats_chart_board']      = 'Posts made - %s';
$language['poststats_chart_site']       = 'Posts made - all listed boards';
// The rate tiles above each chart.
$language['poststats_tile_today']       = 'Posts today';
// The rate is for the span currently selected, so the label names it: %s is that span.
$language['poststats_tile_per_month']   = 'Posts per month (%s)';
$language['poststats_tile_per_day']     = 'Posts per day (%s)';
$language['poststats_tile_per_hour']    = 'Posts per hour (%s)';
$language['poststats_tile_total']       = 'Posts made';
$language['poststats_tile_first_post']  = 'First post';
$language['poststats_tile_latest_no']   = 'Latest No.';
// Zoom links. postStatsRenderer::RANGES names these keys rather than the text itself.
$language['poststats_range_30d']        = '30 days';
$language['poststats_range_90d']        = '90 days';
$language['poststats_range_1y']         = '1 year';
$language['poststats_range_all']        = 'All time';
// Sits above the per-board breakdown: %s is how many days its rates cover.
$language['poststats_table_caption']    = 'Rates over the last %s days. Posts made is the lifetime total.';
// Column headings of the per-board breakdown.
$language['poststats_col_board']        = 'Board';
$language['poststats_col_today']        = 'Today';
$language['poststats_col_per_month']    = 'Posts/month';
$language['poststats_col_per_day']      = 'Posts/day';
$language['poststats_col_per_hour']     = 'Posts/hour';
$language['poststats_col_total']        = 'Posts made';
$language['poststats_col_first_post']   = 'First post';
// Bar tooltips: %1$s the day or span, %2$s the count, %3$s the daily average.
$language['poststats_bar']              = '%1$s: %2$s posts';
$language['poststats_bar_rate']         = '%1$s: %2$s posts (%3$s/day)';
$language['poststats_bar_span']         = '%1$s to %2$s';
// Wraps a tooltip for the bucket that is still filling up.
$language['poststats_bar_partial']      = '%s - in progress';
// One segment of a site-wide bar: %1$s the day or span, %2$s the board, %3$s the count.
$language['poststats_segment']          = '%1$s: %2$s posts';

// ── Board / global config editor field descriptions ──────────────────────────────
// One entry per schema field (see configs/*.php and module/{name}/config.php).

// configs/appearance.php
$language['config_desc_HOME'] = 'The site front page: the [Home] button and the staff nav\'s front page entries link here. Defaults to the backend directory, where index.php serves the front page.';
$language['config_desc_FOOTTEXT'] = 'HTML shown at the bottom of the page.';
$language['config_desc_REF_URL'] = 'URL prefix for outbound links (e.g. https://jump.example.net).';
$language['config_desc_TEMPLATE_FILE'] = 'Template directory for the index page.';
$language['config_desc_REPLY_TEMPLATE_FILE'] = 'Template directory for the thread/reply page.';
$language['config_desc_TOP_THREAD_PAGER'] = 'Render a thread pager at the top of the thread.';
$language['config_desc_RENDER_REPLY_NUMBER'] = 'Show the sequential reply number for each post within a thread.';
$language['config_desc_DELETED_POST_STUBS'] = 'Leave a placeholder where a deleted reply was, saying whether the poster or staff deleted it. Staff who can view deleted posts still see the whole post.';
$language['config_desc_REPLIES_PER_PAGE'] = 'Replies shown (excluding OP) per thread page.';
$language['config_desc_PAGE_DEF'] = 'How many threads per index page.';
$language['config_desc_ADMIN_PAGE_DEF'] = 'How many replies per page in the admin panel.';
$language['config_desc_RE_DEF'] = 'Replies shown per thread on the index.';
$language['config_desc_STICKY_RE_DEF'] = 'Replies shown per sticky thread on the index. Never more than the normal amount.';
$language['config_desc_RE_PAGE_DEF'] = 'Replies shown on the thread page.';
$language['config_desc_MAX_RES'] = 'How many replies before a thread is auto-saged.';
$language['config_desc_MAX_THREAD_AMOUNT'] = 'Threads beyond this are pruned oldest-first.';
$language['config_desc_MAX_AGE_TIME'] = 'How long a thread accepts age replies, in hours (0 = always).';
$language['config_desc_STATIC_HTML_UNTIL'] = 'How many index pages are statically generated (-1 = all, 0 = portal only).';
$language['config_desc_GZIP_COMPRESS_LEVEL'] = 'Gzip compression level (1-9, 0 = off).';
$language['config_desc_MINIFY_HTML'] = 'Remove unnecessary whitespace from generated HTML.';
$language['config_desc_AUTO_LINK'] = 'Turn URLs in comments into links.';
$language['config_desc_CUSTOM_HEAD'] = 'HTML added to every page <head> on this board, e.g. <script> or <link> tags.';


// configs/misc.php
$language['config_desc_TIME_ZONE'] = 'Offset from UTC, e.g. "-4" for New York or "9" for Japan.';
$language['config_desc_DISCORD_WH'] = 'Webhook URL for post notifications.';
$language['config_desc_IRC_WH'] = 'Webhook URL for post notifications.';
$language['config_desc_ACTIONLOG_MAX_PER_PAGE'] = 'Number of action-log entries shown per page.';
$language['config_desc_STAFF_LOGIN_TIMEOUT'] = 'Inactivity allowed before a staff user is logged out. Must not exceed session.gc_maxlifetime.';
$language['config_desc_LOGIN_MAX_ATTEMPTS'] = 'Failed logins against one account within the window before it is locked out.';
$language['config_desc_LOGIN_MAX_ATTEMPTS_PER_IP'] = 'Failed logins from one IP within the window, across every username, before it is locked out.';
$language['config_desc_LOGIN_ATTEMPT_WINDOW'] = 'How far back failed logins are counted, in seconds. Older failures stop counting.';
$language['config_desc_LOGIN_LOCKOUT_SECONDS'] = 'Lockout applied at the first breach, in seconds. Doubles with every further failure.';
$language['config_desc_LOGIN_LOCKOUT_MAX_SECONDS'] = 'Ceiling the doubling lockout stops at, in seconds.';
$language['config_desc_LOGIN_ATTEMPT_RETENTION_DAYS'] = 'Days a failed login is kept on record before being pruned.';
$language['config_desc_SYSTEMCHAN_NAME'] = 'Name of the system role/user.';
$language['config_desc_FORTUNES'] = 'JSON array of fortunes selected at random by the fortune function.';

// configs/moderation.php
$language['config_desc_BAN_CHECK'] = 'Comprehensive ban-check function.';
$language['config_desc_POST_DELETION_TIME_LIMIT'] = 'Time limit for users deleting their posts, in hours.';

// configs/overboard.php
$language['config_desc_OVERBOARD_TITLE'] = 'Title of the overboard.';
$language['config_desc_OVERBOARD_SUBTITLE'] = 'Subtitle of the overboard.';
$language['config_desc_OVERBOARD_SUB_HEADER_HTML'] = 'HTML shown above the overboard filter box.';
$language['config_desc_OVERBOARD_THREADS_PER_PAGE'] = 'How many threads per overboard page.';
$language['config_desc_OVERBOARD_TEMPLATE'] = 'Template the overboard is drawn with, whichever board it is opened from. Boards sharing one share its cached threads.';
$language['config_desc_THREAD_FRAGMENT_CACHE'] = 'Store each thread\'s rendered markup for anonymous readers of the index, overboard and thread pages until the thread changes. Staff always see a live render.';
$language['config_desc_ADMINBAR_OVERBOARD_BUTTON'] = 'Show an [Overboard] link on the admin bar.';
$language['config_desc_CONTACT_URL'] = 'Link shown as [Contact] on the admin bar (empty = hidden).';

// configs/posting.php
$language['config_desc_ALWAYS_NOKO'] = 'Redirect to the reply by default.';
$language['config_desc_USE_SAGE_CHECKBOX'] = 'Show the sage checkbox in the post form.';
$language['config_desc_USE_NOKO_CHECKBOX'] = 'Show the noko checkbox in the post form.';
$language['config_desc_USE_DUMP_CHECKBOX'] = 'Show the dump checkbox in the post form.';
$language['config_desc_THREAD_ATTACHMENT_REQUIRED'] = 'New threads must have a file attached.';
$language['config_desc_ALLOW_NONAME'] = 'Allow posters to submit without a name (1 = yes, 0 = no).';
$language['config_desc_CLEAR_SAGE'] = 'Disable sage entirely.';
$language['config_desc_NOTICE_SAGE'] = 'Show a visible "SAGE!" notice.';
$language['config_desc_USE_QUOTESYSTEM'] = 'Enable >>1234 quote links.';
$language['config_desc_USE_CATEGORY'] = 'Enable post categories.';
$language['config_desc_COMM_MAX'] = 'Maximum number of characters in a comment.';
$language['config_desc_INPUT_MAX'] = 'Maximum length of non-message fields (name, subject, etc.).';
$language['config_desc_BR_CHECK'] = 'How many lines to show (0 = no limit).';
$language['config_desc_DEFAULT_NOTITLE'] = 'Title used when none is entered.';
$language['config_desc_DEFAULT_NONAME'] = 'Name used when none is entered.';
$language['config_desc_DEFAULT_NOCOMMENT'] = 'Comment used when none is entered.';
$language['config_desc_ENABLE_TAGS'] = 'Show post tags (requires TAGS defined).';
$language['config_desc_FORCE_TAGS'] = 'Require a tag for new threads.';
$language['config_desc_DEFAULT_TAG'] = 'Default tag key for new threads (a key of TAGS, or empty).';
$language['config_desc_TAGS'] = 'Post tags: JSON object of abbreviation (stored) => display name.';

// configs/uploads.php
$language['config_desc_ATTACHMENT_UPLOAD_LIMIT'] = 'How many files a user can attach to a single post.';
$language['config_desc_MAX_KB'] = 'Maximum upload size in kilobytes.';
$language['config_desc_STORAGE_LIMIT'] = 'Per-board storage limit (0 = unlimited).';
$language['config_desc_STORAGE_MAX'] = 'Total storage limit.';
$language['config_desc_TEXTBOARD_ONLY'] = 'Completely disable all file features.';
$language['config_desc_RESIMG'] = 'Allow files to be attached to replies.';
$language['config_desc_SHOW_IMGWH'] = 'Display the original width/height of the attachment.';
$language['config_desc_PREVENT_DUPLICATE_FILE_UPLOADS'] = 'Disallow the same file being posted twice.';
$language['config_desc_DUPLICATE_FILE_TIME'] = 'Time a duplicate attachment cannot be re-uploaded.';
$language['config_desc_VIDEO_EXT'] = 'Filetypes loaded as video.';
$language['config_desc_HTTP_UPLOAD_DIFF'] = 'Upload timing tolerance.';
$language['config_desc_ALLOW_UPLOAD_EXT'] = 'JSON object of extension => mime-type. Separate mime-types with a comma to accept any of them for that extension.';
$language['config_desc_SITE.DESCRIPTION'] = 'Shown under the front page title and used as the meta description. Hidden on the page while random subtitles are shown.';
$language['config_desc_SITE.FAVICON'] = 'Favicon URL for the front page (empty = none).';
$language['config_desc_SITE.KEYWORDS'] = 'Comma-separated keywords for the front page head.';
$language['config_desc_SITE.LOGO'] = 'Image shown at the top of the front page (empty = none). Uploading a logo from the front page sets this.';
$language['config_desc_SITE.NAME'] = 'Shown as the front page title and in its <title>.';
$language['config_desc_SITE.NAV_LINKS'] = 'Label => URL links shown after the pages in the front page navigation.';
$language['config_desc_SITE.NEWS_PER_PAGE'] = 'How many news entries the front page shows per page.';
$language['config_desc_SITE.RANDOM_SUBTITLES'] = 'Show one of the subtitles below at random instead of the description. With an empty list the description is shown.';
$language['config_desc_SITE.SHOW_POST_STATS'] = 'Show how many posts were made on listed boards in the last hour and the last 24 hours, under the front page subtitle.';
$language['config_desc_SITE.SHOW_BOARD_LIST'] = 'Show a table of the listed boards above the news on the front page.';
$language['config_desc_SITE.BOARD_LIST_STATS'] = 'Show posts per hour, posts per day, users (last 3 days) and total posts in the front page board table, busiest boards first. Off lists the boards in their usual order.';
$language['config_desc_SITE.SHOW_GLOBAL_MESSAGE'] = 'Show the global message on the front page, under the title. Needs the Global Message module on.';
$language['config_desc_SITE.SHOW_BLOTTER'] = 'Show the latest blotter entries on the front page, under the title. Needs the Blotter module on.';
$language['config_desc_SITE.SHOW_TITLE'] = 'Turn off when the logo already carries the name.';
$language['config_desc_SITE.SUBTITLES'] = 'One per entry. Raw HTML, output as written.';
$language['config_desc_SITE.THEME_COLOR'] = 'Browser theme colour, e.g. #880000 (empty = none).';

// module/addInfo/config.php
$language['config_desc_modules.addInfo.ADD_INFO'] = 'JSON array of HTML lines shown by the additional-info module.';

// module/adminDel/config.php
$language['config_desc_modules.adminDel.JANIMUTE_LENGTH'] = 'Janitor mute duration in minutes.';
$language['config_desc_modules.adminDel.JANIMUTE_REASON'] = 'Reason shown for a janitor mute.';

// module/ads/config.php
$language['config_desc_modules.ads.ADS_STICKY_ROTATE_SECONDS'] = 'Seconds between sticky ad rotations.';
$language['config_desc_modules.ads.ADS_INLINE_EVERY_N_THREADS'] = 'Insert an inline ad after every N threads.';
$language['config_desc_modules.ads.ADS_INLINE_COUNT'] = 'Number of ads shown side-by-side in each inline row (1-5).';
$language['config_desc_modules.ads.ADS_POST_AD_EVERY_N_POSTS'] = 'Insert a post-style ad after every N reply posts within a thread.';
$language['config_desc_modules.ads.ADS_SLOT_DIMENSIONS'] = 'One entry per ad slot: slot name => WIDTHxHEIGHT (e.g. 728x90).';
$language['config_desc_modules.debugBar.PROFILER_STAFF_ONLY'] = 'Offer the profile download to logged-in staff only. The timings themselves are shown to every reader of a live page.';

// module/animatedGif/config.php
$language['config_desc_modules.animatedGif.MAX_SIZE_FOR_ANIMATED_GIF'] = 'Largest animated GIF, WebP or PNG that may be played in place of its thumbnail.';
$language['config_desc_modules.animatedGif.AUTO_ANIMATE'] = 'Play every animated upload under the size limit in place of its thumbnail, without the poster ticking the checkbox.';

// module/antiFlood/config.php
$language['config_desc_modules.antiFlood.POST_COOLDOWN'] = 'Seconds an address must wait between any two posts on this board (0 = off).';
$language['config_desc_modules.antiFlood.FILE_POST_COOLDOWN'] = 'Seconds an address must wait after a post with a file before posting another file (0 = off).';
$language['config_desc_modules.antiFlood.THREAD_COOLDOWN'] = 'Seconds an address must wait between starting two threads (0 = off).';
$language['config_desc_modules.antiFlood.BOARD_THREAD_COOLDOWN'] = 'Seconds after any new thread before anyone can start another one on this board (0 = off).';
$language['config_desc_modules.antiFlood.BURST_POSTS'] = 'Posts an address may make within the burst window; the next one is refused and the address muted (0 = off).';
$language['config_desc_modules.antiFlood.BURST_WINDOW'] = 'Length of the burst window, in seconds.';
$language['config_desc_modules.antiFlood.BURST_MUTE_SECONDS'] = 'How long a burst mute lasts, in seconds. It blocks posting on every board.';
$language['config_desc_modules.antiFlood.SURGE_ENABLED'] = 'Tighten every limit while the whole board is posting faster than the surge threshold.';
$language['config_desc_modules.antiFlood.SURGE_POSTS_PER_MINUTE'] = 'Board-wide posts per minute at which every cooldown is multiplied and the burst cap divided by the surge factor.';
$language['config_desc_modules.antiFlood.SURGE_FACTOR'] = 'How much stricter the limits get during a surge.';
$language['config_desc_modules.antiFlood.SURGE_LOCK_ENABLED'] = 'Lock the board down to returning posters by itself once it passes the auto lock-down threshold. Needs the lock-down module.';
$language['config_desc_modules.antiFlood.SURGE_LOCK_PER_MINUTE'] = 'Board-wide posts per minute at which the board locks down to returning posters.';
$language['config_desc_modules.antiFlood.SURGE_LOCK_MINUTES'] = 'How long an automatic lock-down lasts; posts past the threshold keep extending it.';
$language['config_desc_modules.antiFlood.SAME_COMMENT_TIME_WINDOW'] = 'Seconds between posts that can share the same comment.';
$language['config_desc_modules.antiFlood.SAME_THREAD_COMMENT_TIME_WINDOW'] = 'Seconds between OP posts that can share the same comment (0 = off).';
$language['config_desc_modules.antiFlood.ALLOWED_COMMENT_REPETITIONS'] = 'How many identical comments are allowed in the window before older ones are pruned.';

// module/antiSpam/config.php
$language['config_desc_modules.antiSpam.FILTER_BAN_TIME'] = 'Ban duration when a spam filter triggers, in hours.';
$language['config_desc_modules.antiSpam.HIT_RETENTION_DAYS'] = 'How long a record of a post the spam filter refused is kept for review, in days. 0 keeps them all.';

// module/blotter/config.php
$language['config_desc_modules.blotter.BLOTTER_PREVIEW_AMOUNT'] = 'Number of blotter entries previewed on the index and thread view.';

// module/countryFlags/config.php
$language['config_desc_modules.countryFlags.FLAG_MODE'] = 'Whether flags are shown by default, and what "flag" in a poster\'s email field does.';
$language['config_option_modules.countryFlags.FLAG_MODE.1'] = 'Shown; posters hide theirs with "flag"';
$language['config_option_modules.countryFlags.FLAG_MODE.2'] = 'Hidden; posters show theirs with "flag"';
$language['config_desc_modules.countryFlags.DISPLAYFLAG_TOGGLE'] = 'When flags are hidden by default, let OPs show flags on every post in their thread with "displayflag" in the email field.';

// module/proxyCheck/config.php
$language['config_desc_modules.proxyCheck.TOR_LIST_URLS'] = 'Tor exit lists, one URL per line: plain address lists or Onionoo details JSON. IPv6 exits count for their whole /64.';
$language['config_desc_modules.proxyCheck.VPN_LIST_URLS'] = 'Lists of VPN and datacenter addresses or CIDR ranges, one list URL per line.';
$language['config_desc_modules.proxyCheck.REFRESH_HOURS'] = 'How often the lists are downloaded again. The refresh runs in the background after a post.';

// module/deletedPosts/config.php
$language['config_desc_modules.deletedPosts.DELETED_POSTS_TEMPLATE'] = 'Template used to render deleted posts.';
$language['config_desc_modules.deletedPosts.PRUNE_TIME'] = 'How long deleted-post records are retained, in hours.';

// module/dice/config.php
$language['config_desc_modules.edit.ALLOW_USER_EDIT'] = 'Let people edit their own posts by entering the post password.';
$language['config_desc_modules.edit.USER_EDIT_TIME_LIMIT'] = 'How many hours after posting someone may still edit their own post. 0 removes the limit.';
$language['config_desc_modules.edit.ATTACHMENT_EDIT_TIME_LIMIT'] = 'How many hours after posting someone may still add or drop attachments on their own post. 0 removes the limit.';
$language['config_desc_modules.dice.DICE_AMOUNT_LIMIT'] = 'Maximum number of dice per roll.';
$language['config_desc_modules.dice.DICE_FACE_LIMIT'] = 'Maximum number of faces per die.';
$language['config_desc_modules.dice.EMAIL_DICE_ROLL'] = 'Allow rolling dice from the email field.';
$language['config_desc_modules.dice.COMMENT_DICE_ROLL'] = 'Allow rolling dice from the comment.';

// module/displayId/config.php
$language['config_desc_modules.displayId.DISP_ID'] = 'When poster IDs are enabled: false = OPs opt in via mail, true = always on.';

// module/displayIp/config.php
$language['config_desc_modules.displayIp.IPTOGGLE'] = 'Which posts show part of the poster\'s IP address.';
$language['config_option_modules.displayIp.IPTOGGLE.1'] = 'Threads whose OP has "displayip" in the email field';
$language['config_option_modules.displayIp.IPTOGGLE.2'] = 'Every post';
$language['config_desc_modules.viewPosts.SHOW_VISITOR_TOKEN'] = 'Show a short label for the browser each post was made with, beside its IP. Tells apart people sharing one address.';

// module/emotes/config.php
$language['config_desc_modules.emotes.KAOMOJI'] = 'JSON object of display text => value inserted into the comment.';
$language['config_desc_modules.emotes.EMOTES'] = 'JSON object of emote name => image filename (from static/image/emotes/).';

// module/banner/config.php
$language['config_desc_modules.banner.SHOW_TOP_AD'] = 'Show the banner ad above the threads.';
$language['config_desc_modules.banner.SHOW_BOTTOM_AD'] = 'Show the banner ad below the threads.';
$language['config_desc_modules.banner.SHOW_BOARD_BANNER'] = 'Show the board banner at the top of the page.';
$language['config_desc_modules.banner.BANNER_AD_ALLOW_SUBMISSIONS'] = 'Let users submit their own banner ads. When off, submissions are rejected and the submission link under the banner is hidden.';
$language['config_desc_modules.banner.BANNER_AD_SUBMISSION_COOLDOWN'] = 'Seconds between banner ad submissions per IP.';
$language['config_desc_modules.banner.BANNER_AD_WIDTH'] = 'Required banner ad width in pixels.';
$language['config_desc_modules.banner.BANNER_AD_HEIGHT'] = 'Required banner ad height in pixels.';
$language['config_desc_modules.banner.BANNER_AD_MAX_FILE_SIZE'] = 'Maximum banner ad file size in bytes.';
$language['config_desc_modules.banner.BOARD_BANNER_ALLOW_SUBMISSIONS'] = 'Let users submit their own board banners. When off, submissions are rejected and the submission link is hidden.';
$language['config_desc_modules.banner.BOARD_BANNER_SUBMISSION_COOLDOWN'] = 'Seconds between board banner submissions per IP.';
$language['config_desc_modules.banner.BOARD_BANNER_WIDTH'] = 'Required board banner width in pixels.';
$language['config_desc_modules.banner.BOARD_BANNER_HEIGHT'] = 'Required board banner height in pixels.';
$language['config_desc_modules.banner.BOARD_BANNER_MAX_FILE_SIZE'] = 'Maximum board banner file size in bytes.';

// module/imageMeta/config.php
$language['config_desc_modules.imageMeta.EXIF_DATA_VIEWER'] = 'Show an EXIF data viewer for images.';
$language['config_desc_modules.imageMeta.IMG_OPS'] = 'ImgOps reverse-image-search portal.';
$language['config_desc_modules.imageMeta.IQDB'] = 'IQDB reverse-image-search portal.';
$language['config_desc_modules.imageMeta.SWFCHAN'] = 'SWFchan archive link.';

// module/indexCommentTruncator/config.php
$language['config_desc_modules.indexCommentTruncator.CHARACTER_PREVIEW_LIMIT'] = 'Max characters shown in an index comment preview.';
$language['config_desc_modules.indexCommentTruncator.LINE_PREVIEW_LIMIT'] = 'Max lines shown in an index comment preview.';

// module/nameRandomizer/config.php
$language['config_desc_modules.nameRandomizer.NAME_RANDOMIZER_TTL'] = 'How long a randomized name persists, in seconds.';
$language['config_desc_modules.nameRandomizer.NAME_RANDOMIZER_NAMES'] = 'JSON array of names picked at random when the name randomizer is enabled.';

// module/oldThread/config.php
$language['config_desc_modules.oldThread.THREAD_REPLY_TIME_LIMIT'] = 'Maximum thread age (hours) allowed for replies (0 = off).';

// module/onlineCounter/config.php
$language['config_desc_modules.onlineCounter.USER_COUNT_DAT_FILE'] = 'Filename used to track viewing IPs (stored in the board storage dir).';
$language['config_desc_modules.onlineCounter.USER_COUNT_TIMEOUT'] = 'How long an IP counts as online, in minutes.';

// module/perceptualBan/config.php
$language['config_desc_modules.perceptualBan.HAMMING_THRESHOLD'] = 'Max Hamming distance for a perceptual hash match.';

// module/postStats/config.php
$language['config_desc_modules.postStats.SHOW_SITE_WIDE'] = 'Show the site-wide post rates below the board ones.';
$language['config_desc_modules.postStats.SHOW_BOARD_TABLE'] = 'Show the per-board breakdown table under the site-wide chart.';
$language['config_desc_modules.postStats.DEFAULT_RANGE_DAYS'] = 'Span the charts open on, in days (0 = all time; 30, 90 and 365 also selectable).';
$language['config_desc_modules.postStats.MAX_BARS'] = 'Most bars a chart may draw before days are grouped into weeks, then months.';

// module/privateMessage/config.php
$language['config_desc_modules.privateMessage.APPEND_TRIP_PM_BUTTON_TO_POST'] = 'Show a private-message button next to tripcoded posts.';
$language['config_desc_modules.privateMessage.SEND_LIMIT'] = 'Most private messages one IP address or one tripcode may send within the window. 0 turns the limit off.';
$language['config_desc_modules.privateMessage.SEND_LIMIT_WINDOW'] = 'Length of the send-limit window, in seconds.';

// module/readOnly/config.php
$language['config_desc_modules.readOnly.ALLOW_REPLY'] = 'Allow replies but disallow new threads when the board is read-only.';

// module/search/config.php
$language['config_desc_modules.search.SEARCH_POSTS_PER_PAGE'] = 'Number of search results shown per page.';
$language['config_desc_modules.search.SEARCH_TEMPLATE'] = 'Template used to render search results.';
$language['config_desc_modules.search.DISPLAY_THREADED_FORMAT'] = 'Display search results in a threaded format.';

// module/segregator/config.php
$language['config_desc_modules.segregator.SEGREGATOR_SUB_DOMAIN'] = 'Subdomain prefix prepended to the file host (empty = disabled).';
$language['config_desc_modules.segregator.SEGREGATOR_COOKIE_NAME'] = 'Name of the access cookie checked by nginx.';
$language['config_desc_modules.segregator.SEGREGATOR_COOKIE_DOMAIN'] = 'Cookie domain scope (empty = current host only).';

// module/soudane/config.php
$language['config_desc_modules.soudane.ENABLE_YEAH'] = 'Enable positive soudane votes.';
$language['config_desc_modules.soudane.ENABLE_NOPE'] = 'Enable negative soudane votes.';
$language['config_desc_modules.soudane.ENABLE_SCORE'] = 'Enable a numeric vote score.';
$language['config_desc_modules.soudane.SHOW_SCORE_ONLY'] = 'Show only the score rather than individual vote buttons.';

// module/spoiler/config.php
$language['config_desc_modules.spoiler.SPOILER_THUMB_W'] = 'Width in pixels of the spoiler thumbnail.';
$language['config_desc_modules.spoiler.SPOILER_THUMB_H'] = 'Height in pixels of the spoiler thumbnail.';

// module/tegaki/config.php
$language['config_desc_modules.tegaki.TEGAKI_TEMPLATE'] = 'Template used for the tegaki (oekaki) page.';

// module/threadList/config.php
$language['config_desc_modules.threadList.THREADLIST_NUMBER'] = 'Number of entries shown per thread-list page.';
$language['config_desc_modules.threadList.FORCE_SUBJECT'] = 'Require a subject for new threads.';
$language['config_desc_modules.threadList.SHOW_IN_MAIN'] = 'Display the thread list on the main page.';
$language['config_desc_modules.threadList.THREADLIST_NUMBER_IN_MAIN'] = 'Number of entries shown on the main page.';
$language['config_desc_modules.threadList.SHOW_FORM'] = 'Display the delete form on the thread list.';
$language['config_desc_modules.threadList.HIGHLIGHT_COUNT'] = 'Reply count above which the count turns red (0 = off).';

// module/wordFilter/config.php
$language['config_desc_modules.wordFilter.FILTERS'] = 'JSON object of regex pattern => replacement HTML.';

// ── Board / global config editor field labels ────────────────────────────────────
// One entry per schema field (see configs/*.php and module/{name}/config.php).

// configs/appearance.php
$language['config_label_HOME'] = 'Front page / home URL';
$language['config_label_FOOTTEXT'] = 'Footer text';
$language['config_label_REF_URL'] = 'Referrer URL prefix';
$language['config_label_TEMPLATE_FILE'] = 'Index template';
$language['config_label_REPLY_TEMPLATE_FILE'] = 'Reply template';
$language['config_label_TOP_THREAD_PAGER'] = 'Top thread pager';
$language['config_label_RENDER_REPLY_NUMBER'] = 'Show reply numbers';
$language['config_label_DELETED_POST_STUBS'] = 'Show placeholders for deleted posts';
$language['config_label_REPLIES_PER_PAGE'] = 'Replies per thread page';
$language['config_label_PAGE_DEF'] = 'Threads per page';
$language['config_label_ADMIN_PAGE_DEF'] = 'Admin replies per page';
$language['config_label_RE_DEF'] = 'Replies shown on index';
$language['config_label_STICKY_RE_DEF'] = 'Sticky replies shown on index';
$language['config_label_RE_PAGE_DEF'] = 'Replies shown on thread';
$language['config_label_MAX_RES'] = 'Replies before auto-sage';
$language['config_label_MAX_THREAD_AMOUNT'] = 'Max threads per board';
$language['config_label_MAX_AGE_TIME'] = 'Age reply window (h)';
$language['config_label_STATIC_HTML_UNTIL'] = 'Static HTML pages';
$language['config_label_GZIP_COMPRESS_LEVEL'] = 'Gzip level';
$language['config_label_MINIFY_HTML'] = 'Minify HTML';
$language['config_label_AUTO_LINK'] = 'Auto-link URLs';
$language['config_label_CUSTOM_HEAD'] = 'Custom head HTML';


// configs/misc.php
$language['config_label_TIME_ZONE'] = 'Time zone';
$language['config_label_DISCORD_WH'] = 'Discord webhook';
$language['config_label_IRC_WH'] = 'IRC webhook';
$language['config_label_ACTIONLOG_MAX_PER_PAGE'] = 'Action log per page';
$language['config_label_STAFF_LOGIN_TIMEOUT'] = 'Staff login timeout (s)';
$language['config_label_LOGIN_MAX_ATTEMPTS'] = 'Failed logins per account';
$language['config_label_LOGIN_MAX_ATTEMPTS_PER_IP'] = 'Failed logins per IP';
$language['config_label_LOGIN_ATTEMPT_WINDOW'] = 'Failed login window (s)';
$language['config_label_LOGIN_LOCKOUT_SECONDS'] = 'Login lockout (s)';
$language['config_label_LOGIN_LOCKOUT_MAX_SECONDS'] = 'Maximum login lockout (s)';
$language['config_label_LOGIN_ATTEMPT_RETENTION_DAYS'] = 'Failed login retention (days)';
$language['config_label_SYSTEMCHAN_NAME'] = 'System user name';
$language['config_label_FORTUNES'] = 'Fortunes';

// configs/moderation.php
$language['config_label_BAN_CHECK'] = 'Ban check';
$language['config_label_POST_DELETION_TIME_LIMIT'] = 'Post deletion time limit (h)';

// configs/modules.php
$language['config_label_ModuleList.catalog'] = 'Catalog';
$language['config_label_ModuleList.search'] = 'Search';
$language['config_label_ModuleList.threadList'] = 'Thread list';
$language['config_label_ModuleList.postStats'] = 'Post statistics';
$language['config_label_ModuleList.rebuild'] = 'Rebuild';
$language['config_label_ModuleList.adminDel'] = 'Admin delete';
$language['config_label_ModuleList.adminBan'] = 'Admin ban';
$language['config_label_ModuleList.fileBan'] = 'File ban';
$language['config_label_ModuleList.globalMessage'] = 'Global message';
$language['config_label_ModuleList.blotter'] = 'Blotter';
$language['config_label_ModuleList.janitor'] = 'Janitor';
$language['config_label_ModuleList.moveThread'] = 'Move thread';
$language['config_label_ModuleList.rawHtml'] = 'Raw HTML';
$language['config_label_ModuleList.deletedPosts'] = 'Deleted posts';
$language['config_label_ModuleList.recentPosts'] = 'Recent posts';
$language['config_label_ModuleList.cssHax'] = 'CSS hax';
$language['config_label_ModuleList.notes'] = 'Notes';
$language['config_label_ModuleList.hostNotes'] = 'Host notes';
$language['config_label_ModuleList.edit'] = 'Edit posts';
$language['config_label_ModuleList.perceptualBan'] = 'Perceptual ban';
$language['config_label_ModuleList.excimerViewer'] = 'Excimer profile viewer';
$language['config_label_ModuleList.anonIp'] = 'Anonymize IPs';
$language['config_label_ModuleList.threadCache'] = 'Thread cache statistics';
$language['config_label_ModuleList.autoSage'] = 'Auto-sage';
$language['config_label_ModuleList.lockThread'] = 'Lock thread';
$language['config_label_ModuleList.oldThread'] = 'Old thread';
$language['config_label_ModuleList.sticky'] = 'Sticky';
$language['config_label_ModuleList.antiSpam'] = 'Anti-spam';
$language['config_label_ModuleList.csrfPrevent'] = 'CSRF prevention';
$language['config_label_ModuleList.bbCode'] = 'BBCode';
$language['config_label_ModuleList.emoji'] = 'Emoji';
$language['config_label_ModuleList.wordFilter'] = 'Word filter';
$language['config_label_ModuleList.countryFlags'] = 'Country flags';
$language['config_label_ModuleList.proxyCheck'] = 'Proxy check icons';
$language['config_label_ModuleList.antiFlood'] = 'Anti-flood';
$language['config_label_ModuleList.fieldTraps'] = 'Field traps';
$language['config_label_ModuleList.readOnly'] = 'Read-only';
$language['config_label_ModuleList.viewPosts'] = 'View posts';
$language['config_label_ModuleList.displayId'] = 'Display ID';
$language['config_label_ModuleList.dice'] = 'Dice';
$language['config_label_ModuleList.tripcode'] = 'Tripcode';
$language['config_label_ModuleList.displayIp'] = 'Display IP';
$language['config_label_ModuleList.animatedGif'] = 'Animated images';
$language['config_label_ModuleList.tegaki'] = 'Tegaki (oekaki)';
$language['config_label_ModuleList.quickReply'] = 'Quick reply';
$language['config_label_ModuleList.spoiler'] = 'Spoiler';
$language['config_label_ModuleList.threadWatcher'] = 'Thread watcher';
$language['config_label_ModuleList.threadMod'] = 'Thread moderation (OP tools)';
$language['config_label_ModuleList.sideNav'] = 'Side navigation';
$language['config_label_ModuleList.lockDown'] = 'Lock-down (only returning posters may post)';
$language['config_label_ModuleList.soudane'] = 'Soudane (voting)';
$language['config_label_ModuleList.postApi'] = 'Post API';
$language['config_label_ModuleList.privateMessage'] = 'Private messages';
$language['config_label_ModuleList.imageMeta'] = 'Image metadata';
$language['config_label_ModuleList.onlineCounter'] = 'Online counter';
$language['config_label_ModuleList.ads'] = 'Ads';
$language['config_label_ModuleList.debugBar'] = 'Debug bar (page timings and profiler)';
$language['config_label_ModuleList.banner'] = 'Banners';
$language['config_label_ModuleList.addInfo'] = 'Additional info';
$language['config_label_ModuleList.imageServer'] = 'Image server';
$language['config_label_ModuleList.filter'] = 'Filter';
$language['config_label_ModuleList.indexCommentTruncator'] = 'Index comment truncator';
$language['config_label_ModuleList.emotes'] = 'Emotes';
$language['config_label_ModuleList.nameRandomizer'] = 'Name randomizer';
$language['config_label_ModuleList.youtubeEmbed'] = 'YouTube embed';
$language['config_label_ModuleList.segregator'] = 'Segregator';
$language['config_label_ModuleList.linkCleaner'] = 'Link cleaner';

// configs/overboard.php
$language['config_label_OVERBOARD_TITLE'] = 'Overboard title';
$language['config_label_OVERBOARD_SUBTITLE'] = 'Overboard subtitle';
$language['config_label_OVERBOARD_SUB_HEADER_HTML'] = 'Overboard sub-header HTML';
$language['config_label_OVERBOARD_THREADS_PER_PAGE'] = 'Overboard threads per page';
$language['config_label_OVERBOARD_TEMPLATE'] = 'Overboard template';
$language['config_label_THREAD_FRAGMENT_CACHE'] = 'Cache rendered threads';
$language['config_label_ADMINBAR_OVERBOARD_BUTTON'] = 'Overboard admin-bar button';
$language['config_label_CONTACT_URL'] = 'Contact URL';

// configs/posting.php
$language['config_label_ALWAYS_NOKO'] = 'Always noko';
$language['config_label_USE_SAGE_CHECKBOX'] = 'Show sage checkbox';
$language['config_label_USE_NOKO_CHECKBOX'] = 'Show noko checkbox';
$language['config_label_USE_DUMP_CHECKBOX'] = 'Show dump checkbox';
$language['config_label_THREAD_ATTACHMENT_REQUIRED'] = 'Require file for new threads';
$language['config_label_ALLOW_NONAME'] = 'Allow no name';
$language['config_label_CLEAR_SAGE'] = 'Disable sage';
$language['config_label_NOTICE_SAGE'] = 'Visible sage';
$language['config_label_USE_QUOTESYSTEM'] = 'Enable quote links';
$language['config_label_USE_CATEGORY'] = 'Enable categories';
$language['config_label_COMM_MAX'] = 'Max comment length';
$language['config_label_INPUT_MAX'] = 'Max field length';
$language['config_label_BR_CHECK'] = 'Line limit';
$language['config_label_DEFAULT_NOTITLE'] = 'Default title';
$language['config_label_DEFAULT_NONAME'] = 'Default name';
$language['config_label_DEFAULT_NOCOMMENT'] = 'Default comment';
$language['config_label_ENABLE_TAGS'] = 'Enable tags';
$language['config_label_FORCE_TAGS'] = 'Force tags';
$language['config_label_DEFAULT_TAG'] = 'Default tag';
$language['config_label_TAGS'] = 'Tags';

// configs/uploads.php
$language['config_label_ATTACHMENT_UPLOAD_LIMIT'] = 'Attachments per post';
$language['config_label_MAX_KB'] = 'Max upload size (KB)';
$language['config_label_STORAGE_LIMIT'] = 'Storage limit';
$language['config_label_STORAGE_MAX'] = 'Total storage max';
$language['config_label_TEXTBOARD_ONLY'] = 'Textboard only';
$language['config_label_RESIMG'] = 'Allow files in replies';
$language['config_label_SHOW_IMGWH'] = 'Show image dimensions';
$language['config_label_PREVENT_DUPLICATE_FILE_UPLOADS'] = 'Prevent duplicate uploads';
$language['config_label_DUPLICATE_FILE_TIME'] = 'Duplicate file window (s)';
$language['config_label_VIDEO_EXT'] = 'Video extensions';
$language['config_label_HTTP_UPLOAD_DIFF'] = 'HTTP upload diff';
$language['config_label_ALLOW_UPLOAD_EXT'] = 'Allowed upload types';

// module/addInfo/config.php
$language['config_label_modules.addInfo.ADD_INFO'] = 'Additional info lines';

// module/adminDel/config.php
$language['config_label_modules.adminDel.JANIMUTE_LENGTH'] = 'Janitor mute length (min)';
$language['config_label_modules.adminDel.JANIMUTE_REASON'] = 'Janitor mute reason';
$language['config_label_modules.adminDel.PostMenu.delete'] = 'Post menu: Delete';
$language['config_label_modules.adminDel.PostMenu.mute'] = 'Post menu: Delete & mute';
$language['config_label_modules.adminDel.PostMenu.deletePurge'] = 'Post menu: Delete & purge';
$language['config_label_modules.adminDel.AttachmentMenu.deleteFile'] = 'File menu: Delete file';

// module/ads/config.php
$language['config_label_modules.ads.ADS_STICKY_ROTATE_SECONDS'] = 'Sticky ad rotate (s)';
$language['config_label_modules.ads.ADS_INLINE_EVERY_N_THREADS'] = 'Inline ad every N threads';
$language['config_label_modules.ads.ADS_INLINE_COUNT'] = 'Inline ads per row';
$language['config_label_modules.ads.ADS_POST_AD_EVERY_N_POSTS'] = 'Post ad every N posts';
$language['config_label_modules.ads.ADS_SLOT_DIMENSIONS'] = 'Ad slot dimensions';
$language['config_label_modules.debugBar.PROFILER_STAFF_ONLY'] = 'Profiler for staff only';

// module/animatedGif/config.php
$language['config_label_modules.animatedGif.MAX_SIZE_FOR_ANIMATED_GIF'] = 'Max animated image size (KB)';
$language['config_label_modules.animatedGif.AUTO_ANIMATE'] = 'Animate uploads automatically';
$language['config_label_modules.animatedGif.AttachmentMenu.animateGif'] = 'File menu: Animated GIF';

// module/antiFlood/config.php
$language['config_label_modules.antiFlood.POST_COOLDOWN'] = 'Post cooldown (s)';
$language['config_label_modules.antiFlood.FILE_POST_COOLDOWN'] = 'File post cooldown (s)';
$language['config_label_modules.antiFlood.THREAD_COOLDOWN'] = 'Thread cooldown per address (s)';
$language['config_label_modules.antiFlood.BOARD_THREAD_COOLDOWN'] = 'Thread cooldown for the board (s)';
$language['config_label_modules.antiFlood.BURST_POSTS'] = 'Burst cap (posts)';
$language['config_label_modules.antiFlood.BURST_WINDOW'] = 'Burst window (s)';
$language['config_label_modules.antiFlood.BURST_MUTE_SECONDS'] = 'Burst mute length (s)';
$language['config_label_modules.antiFlood.SURGE_ENABLED'] = 'Surge limits';
$language['config_label_modules.antiFlood.SURGE_POSTS_PER_MINUTE'] = 'Surge threshold (posts/min)';
$language['config_label_modules.antiFlood.SURGE_FACTOR'] = 'Surge factor';
$language['config_label_modules.antiFlood.SURGE_LOCK_ENABLED'] = 'Auto lock-down';
$language['config_label_modules.antiFlood.SURGE_LOCK_PER_MINUTE'] = 'Auto lock-down threshold (posts/min)';
$language['config_label_modules.antiFlood.SURGE_LOCK_MINUTES'] = 'Auto lock-down length (min)';
$language['config_label_modules.antiFlood.SAME_COMMENT_TIME_WINDOW'] = 'Same-comment window (s)';
$language['config_label_modules.antiFlood.SAME_THREAD_COMMENT_TIME_WINDOW'] = 'Same OP-comment window (s)';
$language['config_label_modules.antiFlood.ALLOWED_COMMENT_REPETITIONS'] = 'Allowed comment repetitions';

// module/antiSpam/config.php
$language['config_label_modules.antiSpam.FILTER_BAN_TIME'] = 'Filter ban time (h)';
$language['config_label_modules.antiSpam.HIT_RETENTION_DAYS'] = 'Keep filter hits (days)';
$language['config_label_modules.antiSpam.PostMenu.filterPost'] = 'Post menu: Filter post';

// module/bbCode/config.php
$language['config_label_modules.bbCode.supportBold'] = 'Bold';
$language['config_label_modules.bbCode.supportSpoiler'] = 'Spoiler';
$language['config_label_modules.bbCode.supportStrikeThrough'] = 'Strikethrough';
$language['config_label_modules.bbCode.supportHeading'] = 'Heading';
$language['config_label_modules.bbCode.supportCode'] = 'Code';
$language['config_label_modules.bbCode.supportCodeBlocks'] = 'Code blocks';
$language['config_label_modules.bbCode.supportItalic'] = 'Italic';
$language['config_label_modules.bbCode.supportUnderline'] = 'Underline';
$language['config_label_modules.bbCode.supportParagraph'] = 'Paragraph';
$language['config_label_modules.bbCode.supportSw'] = 'Strange-world AA';
$language['config_label_modules.bbCode.supportColor'] = 'Color';
$language['config_label_modules.bbCode.supportColorBg'] = 'Background color';
$language['config_label_modules.bbCode.supportNeon'] = 'Neon';
$language['config_label_modules.bbCode.supportTextShadow'] = 'Text shadow';
$language['config_label_modules.bbCode.supportPartybus'] = 'Partybus';
$language['config_label_modules.bbCode.supportEcho'] = 'Echo';
$language['config_label_modules.bbCode.supportFontSize'] = 'Font size';
$language['config_label_modules.bbCode.supportPre'] = 'Pre';
$language['config_label_modules.bbCode.supportQuote'] = 'Quote';
$language['config_label_modules.bbCode.supportRuby'] = 'Ruby';
$language['config_label_modules.bbCode.supportEmail'] = 'Email';
$language['config_label_modules.bbCode.supportScroll'] = 'Scroll';
$language['config_label_modules.bbCode.supportKao'] = 'Kao';

// module/blotter/config.php
$language['config_label_modules.blotter.BLOTTER_PREVIEW_AMOUNT'] = 'Blotter preview amount';

// module/countryFlags/config.php
$language['config_label_modules.countryFlags.FLAG_MODE'] = 'Country flag mode';
$language['config_label_modules.countryFlags.DISPLAYFLAG_TOGGLE'] = 'Allow displayflag threads';

// module/proxyCheck/config.php
$language['config_label_modules.proxyCheck.TOR_LIST_URLS'] = 'Tor exit list URLs';
$language['config_label_modules.proxyCheck.VPN_LIST_URLS'] = 'VPN/datacenter list URLs';
$language['config_label_modules.proxyCheck.REFRESH_HOURS'] = 'List refresh interval (hours)';

// module/deletedPosts/config.php
$language['config_label_modules.deletedPosts.DELETED_POSTS_TEMPLATE'] = 'Deleted posts template';
$language['config_label_modules.deletedPosts.PRUNE_TIME'] = 'Deleted posts prune time (h)';
$language['config_label_modules.deletedPosts.PostMenu.viewDeletedPost'] = 'Post menu: View deletion entry';
$language['config_label_modules.deletedPosts.PostMenu.restoreDeletedPost'] = 'Post menu: Restore post';
$language['config_label_modules.deletedPosts.PostMenu.purgeDeletedPost'] = 'Post menu: Purge post';
$language['config_label_modules.deletedPosts.AttachmentMenu.viewDeletedAttachment'] = 'File menu: View deletion entry';
$language['config_label_modules.deletedPosts.AttachmentMenu.restoreDeletedFile'] = 'File menu: Restore file';
$language['config_label_modules.deletedPosts.AttachmentMenu.purgeDeletedFile'] = 'File menu: Purge file';

// module/dice/config.php
$language['config_label_modules.edit.ALLOW_USER_EDIT'] = 'Allow editing your own posts';
$language['config_label_modules.edit.USER_EDIT_TIME_LIMIT'] = 'Own-post edit time limit (hours)';
$language['config_label_modules.edit.ATTACHMENT_EDIT_TIME_LIMIT'] = 'Own-post attachment edit time limit (hours)';
$language['config_label_modules.dice.DICE_AMOUNT_LIMIT'] = 'Dice amount limit';
$language['config_label_modules.dice.DICE_FACE_LIMIT'] = 'Dice face limit';
$language['config_label_modules.dice.EMAIL_DICE_ROLL'] = 'Dice via email field';
$language['config_label_modules.dice.COMMENT_DICE_ROLL'] = 'Dice via comment';

// module/displayId/config.php
$language['config_label_modules.displayId.DISP_ID'] = 'Always show poster ID';

// module/displayIp/config.php
$language['config_label_modules.displayIp.IPTOGGLE'] = 'IP display toggle';
$language['config_label_modules.viewPosts.SHOW_VISITOR_TOKEN'] = 'Show browser label beside IP';

// module/emotes/config.php
$language['config_label_modules.emotes.KAOMOJI'] = 'Kaomoji';
$language['config_label_modules.emotes.EMOTES'] = 'Emotes';

// module/banner/config.php
$language['config_label_modules.banner.SHOW_TOP_AD'] = 'Show top banner ad';
$language['config_label_modules.banner.SHOW_BOTTOM_AD'] = 'Show bottom banner ad';
$language['config_label_modules.banner.SHOW_BOARD_BANNER'] = 'Show board banner';
$language['config_label_modules.banner.BANNER_AD_ALLOW_SUBMISSIONS'] = 'Allow banner ad submissions';
$language['config_label_modules.banner.BANNER_AD_SUBMISSION_COOLDOWN'] = 'Banner ad submission cooldown (s)';
$language['config_label_modules.banner.BANNER_AD_WIDTH'] = 'Banner ad required width';
$language['config_label_modules.banner.BANNER_AD_HEIGHT'] = 'Banner ad required height';
$language['config_label_modules.banner.BANNER_AD_MAX_FILE_SIZE'] = 'Banner ad max file size (bytes)';
$language['config_label_modules.banner.BOARD_BANNER_ALLOW_SUBMISSIONS'] = 'Allow board banner submissions';
$language['config_label_modules.banner.BOARD_BANNER_SUBMISSION_COOLDOWN'] = 'Board banner submission cooldown (s)';
$language['config_label_modules.banner.BOARD_BANNER_WIDTH'] = 'Board banner required width';
$language['config_label_modules.banner.BOARD_BANNER_HEIGHT'] = 'Board banner required height';
$language['config_label_modules.banner.BOARD_BANNER_MAX_FILE_SIZE'] = 'Board banner max file size (bytes)';

// module/imageMeta/config.php
$language['config_label_modules.imageMeta.EXIF_DATA_VIEWER'] = 'EXIF data viewer';
$language['config_label_modules.imageMeta.IMG_OPS'] = 'ImgOps portal';
$language['config_label_modules.imageMeta.IQDB'] = 'IQDB portal';
$language['config_label_modules.imageMeta.SWFCHAN'] = 'SWFchan archive';
$language['config_label_modules.imageMeta.AttachmentMenu.exif'] = 'File menu: EXIF';
$language['config_label_modules.imageMeta.AttachmentMenu.imgops'] = 'File menu: ImgOps';
$language['config_label_modules.imageMeta.AttachmentMenu.iqdb'] = 'File menu: iqdb';
$language['config_label_modules.imageMeta.AttachmentMenu.swfchan'] = 'File menu: swfchan';

// module/indexCommentTruncator/config.php
$language['config_label_modules.indexCommentTruncator.CHARACTER_PREVIEW_LIMIT'] = 'Preview character limit';
$language['config_label_modules.indexCommentTruncator.LINE_PREVIEW_LIMIT'] = 'Preview line limit';

// module/nameRandomizer/config.php
$language['config_label_modules.nameRandomizer.NAME_RANDOMIZER_TTL'] = 'Name randomizer TTL (s)';
$language['config_label_modules.nameRandomizer.NAME_RANDOMIZER_NAMES'] = 'Name randomizer pool';

// module/oldThread/config.php
$language['config_label_modules.oldThread.THREAD_REPLY_TIME_LIMIT'] = 'Thread reply time limit (h)';

// module/onlineCounter/config.php
$language['config_label_modules.onlineCounter.USER_COUNT_DAT_FILE'] = 'Online counter data file';
$language['config_label_modules.onlineCounter.USER_COUNT_TIMEOUT'] = 'Online counter timeout (min)';

// module/perceptualBan/config.php
$language['config_label_modules.perceptualBan.HAMMING_THRESHOLD'] = 'Hamming threshold';
$language['config_label_modules.perceptualBan.AttachmentMenu.BanFile'] = 'File menu: Ban file';
$language['config_label_modules.perceptualBan.AttachmentMenu.BanDeleteFile'] = 'File menu: Ban and delete file';

// module/postStats/config.php
$language['config_label_modules.postStats.SHOW_SITE_WIDE'] = 'Show site-wide statistics';
$language['config_label_modules.postStats.SHOW_BOARD_TABLE'] = 'Show per-board breakdown';
$language['config_label_modules.postStats.DEFAULT_RANGE_DAYS'] = 'Default chart span (days)';
$language['config_label_modules.postStats.MAX_BARS'] = 'Maximum chart bars';

// module/privateMessage/config.php
$language['config_label_modules.privateMessage.APPEND_TRIP_PM_BUTTON_TO_POST'] = 'Append PM button to posts';
$language['config_label_modules.privateMessage.SEND_LIMIT'] = 'Send limit';
$language['config_label_modules.privateMessage.SEND_LIMIT_WINDOW'] = 'Send limit window (seconds)';

// module/readOnly/config.php
$language['config_label_modules.readOnly.ALLOW_REPLY'] = 'Allow replies when read-only';

// module/search/config.php
// module/recentPosts/config.php
$language['config_label_modules.recentPosts.RECENT_POSTS_PER_PAGE'] = 'Recent posts per page';
$language['config_desc_modules.recentPosts.RECENT_POSTS_PER_PAGE'] = 'How many posts the Recent posts mod page shows at a time.';
$language['config_label_modules.recentPosts.RECENT_POSTS_TEMPLATE'] = 'Recent posts template';
$language['config_desc_modules.recentPosts.RECENT_POSTS_TEMPLATE'] = 'Template the Recent posts mod page draws posts with.';

// module/recentPosts/moduleAdmin.php
$language['recent_posts_filter'] = 'Filter recent posts';
$language['recent_posts_none'] = 'No posts found!';

$language['config_label_modules.search.SEARCH_POSTS_PER_PAGE'] = 'Search results per page';
$language['config_label_modules.search.SEARCH_TEMPLATE'] = 'Search template';
$language['config_label_modules.search.DISPLAY_THREADED_FORMAT'] = 'Threaded search format';

// module/segregator/config.php
$language['config_label_modules.segregator.SEGREGATOR_SUB_DOMAIN'] = 'Segregator subdomain';
$language['config_label_modules.segregator.SEGREGATOR_COOKIE_NAME'] = 'Segregator cookie name';
$language['config_label_modules.segregator.SEGREGATOR_COOKIE_DOMAIN'] = 'Segregator cookie domain';

// module/soudane/config.php
$language['config_label_modules.soudane.ENABLE_YEAH'] = 'Enable "yeah" votes';
$language['config_label_modules.soudane.ENABLE_NOPE'] = 'Enable "nope" votes';
$language['config_label_modules.soudane.ENABLE_SCORE'] = 'Enable score';
$language['config_label_modules.soudane.SHOW_SCORE_ONLY'] = 'Show score only';
$language['config_label_modules.soudane.PostMenu.viewVotes'] = 'Post menu: View votes';

// module/spoiler/config.php
$language['config_label_modules.spoiler.SPOILER_THUMB_W'] = 'Spoiler thumb width';
$language['config_label_modules.spoiler.SPOILER_THUMB_H'] = 'Spoiler thumb height';
$language['config_label_modules.spoiler.AttachmentMenu.toggleSpoiler'] = 'File menu: Spoiler';

// module/tegaki/config.php
$language['config_label_modules.tegaki.TEGAKI_TEMPLATE'] = 'Tegaki template';

// module/threadList/config.php
$language['config_label_modules.threadList.THREADLIST_NUMBER'] = 'Thread list per page';
$language['config_label_modules.threadList.FORCE_SUBJECT'] = 'Force subject';
$language['config_label_modules.threadList.SHOW_IN_MAIN'] = 'Show thread list on main';
$language['config_label_modules.threadList.THREADLIST_NUMBER_IN_MAIN'] = 'Thread list on main count';
$language['config_label_modules.threadList.SHOW_FORM'] = 'Show thread-list delete form';
$language['config_label_modules.threadList.HIGHLIGHT_COUNT'] = 'Popular reply highlight';

// module/wordFilter/config.php
$language['config_label_modules.wordFilter.FILTERS'] = 'Word filters';

// module/report
$language['report_widget_label'] = 'Report';
$language['report_widget_title'] = 'Report post';

// Debug bar
$language['debugbar_total_time'] = 'Total';
$language['debugbar_cpu'] = 'CPU';
$language['debugbar_cpu_hint'] = 'CPU time of the whole server process during this request. Above 100%% means other threads of the same process were busy too, as under a threaded web server.';
$language['debugbar_queries'] = 'Queries';
$language['debugbar_memory'] = 'Peak memory';
$language['debugbar_profile'] = 'Download profile';
$language['debugbar_profile_hint'] = 'Reload this page under the Excimer sampler and download the result as speedscope JSON';
$language['debugbar_profile_unavailable'] = 'Profiler unavailable';
$language['debugbar_profile_unavailable_hint'] = 'The excimer PHP extension (1.1 or newer) is not loaded';
$language['report_widget_view_reports'] = 'View reports';
$language['widget_submenu_thread'] = 'Thread';
$language['report_adminbar_link'] = 'My reports';
$language['report_form_title'] = 'Report a post';
$language['report_reason_hint'] = 'Optional. Describe what\'s wrong with it.';
$language['report_submit'] = 'Send report';
$language['report_submitted'] = 'Your report on No.%1$s has been sent';
$language['report_submitted_title'] = 'Report sent';
$language['report_notification_title'] = 'New post report';

$language['report_error_banned'] = 'You are banned and cannot report posts.';
$language['report_error_post_not_found'] = 'That post could not be found.';
$language['report_error_already_reported'] = 'You have already reported this post';
$language['report_error_too_many_open'] = 'You have too many open reports. Please wait for staff to handle them.';
$language['report_error_reason_too_long'] = 'Your reason is too long. The limit is %1$s characters';
$language['report_error_not_found'] = 'Report not found!';
$language['report_error_unknown_action'] = 'Unknown report action';
$language['report_error_cannot_approve'] = 'You are not allowed to approve reports';
$language['report_error_cannot_dismiss'] = 'You are not allowed to dismiss reports';
$language['report_error_cannot_clear'] = 'You are not allowed to clear the reports on a post';

$language['report_status_pending'] = 'Awaiting review';
$language['report_status_approved'] = 'Approved';
$language['report_status_dismissed'] = 'Dismissed';

$language['report_my_reports_title'] = 'Your reports';
$language['report_my_reports_intro'] = 'Here you can see all reports you\'ve filed and whether the post has been deleted or not, as well as the mod\'s reason.';
$language['report_my_reports_empty'] = 'You haven\'t reported any posts.';

$language['report_admin_title'] = 'Reports';
$language['report_admin_empty'] = 'There are no reports here.';
$language['report_select_disabled_title'] = 'Already actioned — nothing left to decide';
$language['report_nav'] = 'Reports';
$language['report_nav_title'] = 'Manage post reports';
$language['report_nav_unread_title'] = 'Reports you have not read yet';
$language['report_back_to_queue'] = 'Back to reports';
$language['report_view_link'] = 'View';
$language['report_view_title'] = 'Report #%1$s';
$language['report_view_post_stats'] = 'Post report history';
$language['report_post_reports_title'] = 'Reports on post No.%1$s';
$language['report_post_unavailable'] = 'This post is no longer available.';

$language['report_ip_reports_title'] = 'Reports from %1$s';
$language['report_ip_reports_link'] = 'All reports from this reporter';
$language['report_reporter_posts_link'] = 'Reporter\'s posts';
$language['report_reporter_posts_hint'] = 'Every post made from this reporter\'s address, across every board.';
$language['report_clear_ip'] = 'Dismiss all reports from this reporter';
$language['report_clear_ip_row'] = 'Dismiss all from IP';
$language['report_clear_ip_hint'] = 'Closes every report from this address that is still awaiting review.';

$language['report_th_stat'] = 'Report status';
$language['report_th_decision_reasons'] = 'Reasons';
$language['report_action_link'] = 'Action';
$language['report_action_title'] = 'Action this report';
$language['report_post_reported_notice'] = 'This post has been reported.';
$language['report_post_reported_link'] = 'View all reports for post No.%1$s';
$language['report_auto_approved_reason'] = 'The reported post was deleted.';
$language['report_th_count'] = 'Count';
$language['report_stat_total'] = 'Total reports';

$language['report_heading_details'] = 'Report details';
$language['report_heading_post'] = 'Reported post';
$language['report_heading_totals'] = 'Report totals';
$language['report_heading_reports'] = 'Reports';
$language['report_heading_reports_on_post'] = 'Reports on this post';
$language['report_heading_reports_from_ip'] = 'Reports from this reporter';
$language['report_heading_reported_posts'] = 'Posts that have been reported';
$language['report_heading_your_reports'] = 'Reports you have filed';

$language['report_reported_posts_title'] = 'Reported posts';
$language['report_reported_posts_total'] = '%1$s post(s) have been reported.';
$language['report_reported_posts_empty'] = 'No posts have been reported.';

$language['report_decision_heading'] = 'Actions';
$language['report_decision_legend'] = 'Approve and Dismiss act on the reports you tick above; a Dismiss all button acts on every report still awaiting review. Both reasons are optional — the public one is shown to the reporter, the staff-only one is not.';
$language['report_approve'] = 'Approve';
$language['report_approve_hint'] = 'Mark the report as approved and optionally deleting it';
$language['report_delete_post_label'] = 'Delete post?';
$language['report_delete_post_hint'] = 'Ticked, approving deletes the reported post. Untick to agree with the report but leave the post up.';
$language['report_dismiss'] = 'Dismiss';
$language['report_dismiss_hint'] = 'Leaves the post up and closes the selected reports.';
$language['report_clear_post'] = 'Dismiss all reports on this post';
$language['report_clear_post_hint'] = 'Dismisses every report still open on this post.';
$language['report_cleared_default_reason'] = 'All reports for this post dismissed.';
$language['report_public_reason_label'] = 'Public reason';
$language['report_public_reason_hint'] = 'Shown to the person who filed the report, and to other staff.';
$language['report_private_reason_label'] = 'Staff-only reason';
$language['report_private_reason_hint'] = 'Only visible to staff who can see reports. The reporter never sees this.';

$language['report_filter_all'] = 'All';
$language['report_filter_pending'] = 'Awaiting review';
$language['report_filter_approved'] = 'Approved';
$language['report_filter_dismissed'] = 'Dismissed';

$language['report_th_preview'] = 'Preview';
$language['report_th_post'] = 'Post';
$language['report_th_post_number'] = 'Post number';
$language['report_th_board'] = 'Board';
$language['report_th_reason'] = 'Reason';
$language['report_th_reporter_reason'] = 'Reporter reason';
$language['report_th_your_reason'] = 'Your reason';
$language['report_th_staff_reason'] = 'Staff reason';
$language['report_th_ip'] = 'Reporter IP';
$language['report_th_date'] = 'Reported';
$language['report_th_status'] = 'Status';
$language['report_th_actioned_by'] = 'Actioned by';
$language['report_th_actioned_at'] = 'Actioned';
$language['report_th_actions'] = 'Actions';
$language['report_th_stats'] = 'Report history';
$language['report_th_report_count'] = 'Reports';
$language['report_th_pending_count'] = 'Awaiting review';
$language['report_th_approved_count'] = 'Approved';
$language['report_th_dismissed_count'] = 'Dismissed';
$language['report_th_last_reported'] = 'Last reported';

$language['config_label_ModuleList.report'] = 'Post reports';
$language['config_label_ModuleList.staffAlerts'] = 'Staff alerts widget';
$language['config_label_ModuleList.staffNav'] = 'Staff navigation bar';
$language['config_label_SITE.DESCRIPTION'] = 'Site description';
$language['config_label_SITE.FAVICON'] = 'Favicon';
$language['config_label_SITE.KEYWORDS'] = 'Meta keywords';
$language['config_label_SITE.LOGO'] = 'Logo';
$language['config_label_SITE.NAME'] = 'Site name';
$language['config_label_SITE.NAV_LINKS'] = 'Extra navigation links';
$language['config_label_SITE.NEWS_PER_PAGE'] = 'News entries per page';
$language['config_label_SITE.RANDOM_SUBTITLES'] = 'Random subtitles';
$language['config_label_SITE.SHOW_POST_STATS'] = 'Show post counts on the front page';
$language['config_label_SITE.SHOW_BOARD_LIST'] = 'Show the board list on the front page';
$language['config_label_SITE.BOARD_LIST_STATS'] = 'Show board stats in the front page board list';
$language['config_label_SITE.SHOW_GLOBAL_MESSAGE'] = 'Show the global message on the front page';
$language['config_label_SITE.SHOW_BLOTTER'] = 'Show the blotter on the front page';
$language['config_label_SITE.SHOW_TITLE'] = 'Show site name on the front page';
$language['config_label_SITE.SUBTITLES'] = 'Subtitles';
$language['config_label_SITE.THEME_COLOR'] = 'Theme colour';

// module/staffAlerts/config.php
$language['config_label_modules.staffAlerts.POLL_SECONDS'] = 'Staff alerts poll interval';
$language['config_desc_modules.staffAlerts.POLL_SECONDS'] = 'How often, in seconds, the staff alerts widget refreshes its counts.';

// module/report/config.php
$language['config_label_modules.report.REASON_MAX_LENGTH'] = 'Report reason length limit';
$language['config_desc_modules.report.REASON_MAX_LENGTH'] = 'Maximum number of characters a reporter may write in the reason field.';
$language['config_label_modules.report.ENABLE_NOTIFICATIONS'] = 'Report browser notifications';
$language['config_desc_modules.report.ENABLE_NOTIFICATIONS'] = 'Show staff a browser notification for recent reports they have not read yet.';
$language['config_label_modules.report.NOTIFICATION_WINDOW_MINUTES'] = 'Report notification window';
$language['config_desc_modules.report.NOTIFICATION_WINDOW_MINUTES'] = 'How recent a report must be, in minutes, to be worth notifying staff about.';
$language['config_label_modules.report.NOTIFICATION_POLL_SECONDS'] = 'Report notification poll interval';
$language['config_desc_modules.report.NOTIFICATION_POLL_SECONDS'] = 'How often, in seconds, staff pages check for new reports.';
$language['config_label_modules.report.REPORT_POST_TEMPLATE'] = 'Report post preview template';
$language['config_desc_modules.report.REPORT_POST_TEMPLATE'] = 'Template directory used to render reported posts on the staff report pages.';
$language['config_label_modules.report.PostMenu.viewReports'] = 'Post menu: View reports';
$language['config_label_modules.report.PostMenu.reportPost'] = 'Post menu: Report post';

// module/adminBan/config.php
$language['config_label_modules.adminBan.PostMenu.ban'] = 'Post menu: Ban';

// module/janitor/config.php
$language['config_label_modules.janitor.PostMenu.warn'] = 'Post menu: Warn';

// module/edit/config.php
$language['config_label_modules.edit.PostMenu.editPost'] = 'Post menu: Edit';

// module/notes/config.php
$language['config_label_modules.notes.PostMenu.leaveNote'] = 'Post menu: Leave note';

// module/moveThread/config.php
$language['config_label_modules.moveThread.PostMenu.moveThread'] = 'Post menu: Move thread';

// module/cssHax/config.php
$language['config_label_modules.cssHax.PostMenu.cssHax'] = 'Post menu: Css hax';

// module/sticky/config.php
$language['config_label_modules.sticky.PostMenu.sticky'] = 'Post menu: Sticky';

// module/lockThread/config.php
$language['config_label_modules.lockThread.PostMenu.lock'] = 'Post menu: Lock thread';

// module/autoSage/config.php
$language['config_label_modules.autoSage.PostMenu.autosage'] = 'Post menu: Autosage';

// module/viewPosts/config.php
$language['config_label_modules.viewPosts.PostMenu.viewPosts'] = 'Post menu: View posts by user';

// module/filter/config.php
$language['config_label_modules.filter.PostMenu.hide'] = 'Post menu: Hide post';
$language['config_label_modules.filter.AttachmentMenu.hideImage'] = 'File menu: Hide image';

// module/fileBan/config.php
$language['config_label_modules.fileBan.AttachmentMenu.BanFile'] = 'File menu: Ban file';
$language['config_label_modules.fileBan.AttachmentMenu.BanDeleteFile'] = 'File menu: Ban and delete file';

// ─── Ban system (code/Kokonotsuba/ban, module/adminBan) ───────────────────────

// Checkpoints: what a ban can be set to stop.
$language['ban_checkpoint_post'] = 'Posting';
$language['ban_checkpoint_report'] = 'Reporting posts';
$language['ban_checkpoint_banner'] = 'Submitting banners';
$language['ban_checkpoint_soudane'] = 'Voting on posts';
$language['ban_checkpoint_pm'] = 'Private messages';

$language['ban_blocked_generic'] = 'You are banned from doing that.';
$language['ban_blocked_post'] = 'You are banned and cannot post.';
$language['ban_blocked_report'] = 'You are banned and cannot report posts.';
$language['ban_blocked_banner'] = 'You are banned and cannot submit banners.';
$language['ban_blocked_soudane'] = 'You are banned and cannot vote on posts.';
$language['ban_blocked_pm'] = 'You are banned and cannot use private messages.';
$language['ban_view_details'] = 'View ban details';
$language['ban_expired_notice'] = 'Your ban has expired. You can post again now - try that again.';
$language['ban_expired_unread_notice'] = 'You were banned, and the ban has expired, but you need to read it before you can post again.';

// Durations.
$language['ban_duration_none'] = 'none';
$language['ban_duration_permanent'] = 'Permanent';
$language['ban_duration_years'] = '%1$sy';
$language['ban_duration_months'] = '%1$smo';
$language['ban_duration_days'] = '%1$sd';
$language['ban_duration_hours'] = '%1$sh';
$language['ban_duration_minutes'] = '%1$smin';
$language['ban_duration_seconds'] = '%1$ss';

// The banned user's own page.
$language['ban_form_func_link'] = 'Banned?';
$language['ban_page_banned_heading'] = 'You have been banned! ヽ(ー_ー )ノ';
$language['ban_page_warned_heading'] = 'You have been warned! ヽ(ー_ー )ノ';
$language['ban_page_clear_heading'] = 'You are not banned! <span class="ascii">ヽ(´∇`)ノ</span>';
$language['ban_page_clear_text'] = 'You can post!';
$language['ban_page_lapsed_heading'] = 'You were banned!';
$language['ban_page_lapsed_text'] = 'This ban has expired, but it had to be read first. Now that you have seen it, you can post again.';
$language['ban_page_image_alt_banned'] = 'BANNED!';
$language['ban_page_image_alt_clear'] = 'NOT BANNED!';
$language['ban_page_type_ban'] = 'Ban';
$language['ban_page_type_warning'] = 'Warning';
$language['ban_page_scope_global'] = "You've been banned from all boards";
$language['ban_page_scope_board'] = 'Banned from';
$language['ban_page_scope_global_warning'] = "You've been warned on all boards";
$language['ban_page_scope_board_warning'] = 'Warned on';
$language['ban_page_reason_label'] = 'Reason:';
$language['ban_page_filed_on'] = 'Filed on %1$s.';
$language['ban_page_expires_on'] = 'Expires on %1$s (%2$s left).';
$language['ban_page_expired_on'] = 'Expired on %1$s.';
$language['ban_page_permanent'] = 'This ban does not expire.';
$language['ban_no_reason'] = 'No reason given.';
$language['ban_page_post_heading'] = 'The post you were banned for:';

// Appeals, reader side.
$language['ban_appeal_heading'] = 'Appeal this ban';
$language['ban_appeal_hint'] = 'Explain why this ban should be lifted. Staff will read it.';
$language['ban_appeal_submit'] = 'Send appeal';
$language['ban_appeal_placeholder_reason'] = 'Why the ban should be lifted.';
$language['ban_appeal_your_reason'] = 'Your appeal:';
$language['ban_appeal_filed_label'] = 'Filed';
$language['ban_appeal_staff_note'] = 'Staff:';
$language['ban_appeal_status_pending'] = 'Your appeal is being reviewed.';
$language['ban_appeal_status_approved'] = 'Your appeal was accepted.';
$language['ban_appeal_status_denied'] = 'Your appeal was denied.';
$language['ban_appeal_error_disabled'] = 'Ban appeals are not accepted here.';
$language['ban_appeal_error_not_found'] = 'That ban could not be found.';
$language['ban_appeal_error_not_appealable'] = 'There is nothing left to appeal.';
$language['ban_appeal_error_pending'] = 'You already have an appeal waiting to be reviewed.';
$language['ban_appeal_error_cooldown'] = 'You can appeal again in %1$s.';
$language['ban_appeal_error_empty'] = 'Write something in your appeal.';
$language['ban_appeal_error_too_long'] = 'Your appeal is too long. The limit is %1$s characters.';

// Ban form.
$language['ban_form_heading'] = 'Add a ban';
$language['ban_form_label_ip'] = 'IP address';
$language['ban_form_desc_ip'] = "The IP to be banned. You can use '*' for range bans - '127.0.*' bans any IP starting with '127.0.'";
$language['ban_form_label_duration'] = 'Ban duration';
$language['ban_form_desc_duration'] = "Legend: '1y' = 1 year, '1m' = 1 month, '1w' = 1 week, '1d' = 1 day, '1h' = 1 hour, '1s' = 1 second. Decimals work ('1.5y'), and units combine ('1y2m'). '0' files a warning.";
$language['ban_form_label_permanent'] = 'Permanent';
$language['ban_form_desc_permanent'] = 'A permanent ban never expires and can only be lifted by hand.';
$language['ban_form_label_checkpoints'] = 'This ban stops';
$language['ban_form_desc_checkpoints'] = 'Tick everything this ban should block.';
$language['ban_form_select_all'] = 'Select all';
$language['ban_form_label_reason'] = 'Reason for ban';
$language['ban_form_label_public_message'] = 'Public ban message';
$language['ban_form_label_public'] = 'Public ban';
$language['ban_form_label_global'] = 'Global ban';
$language['ban_form_desc_global'] = 'Applies on every board rather than just this one.';
$language['ban_form_label_token'] = 'Also ban this browser';
$language['ban_form_desc_token'] = 'Ties the ban to the browser that made the post, so it follows them to a new address.';
$language['ban_form_desc_token_no_post'] = 'Only available when banning a post: the browser is read off the post itself.';
$language['ban_form_submit'] = 'BAN!';

// Placeholder text, for the fields whose label alone does not say what belongs in them.
$language['ban_form_placeholder_ip'] = '127.0.0.1';
$language['ban_form_placeholder_duration'] = '1d';
$language['ban_form_placeholder_reason'] = 'What they did. They read this on their ban page.';
$language['ban_form_placeholder_private_reason'] = 'Anything other staff should know. Never shown to them.';
$language['ban_form_placeholder_public_message'] = 'Shown under the post they were banned for.';

// Janitor warn form.
$language['warn_form_heading'] = 'Warn user';
$language['warn_form_label_post'] = 'Post number';
$language['warn_form_label_reason'] = 'Reason for warning';
$language['warn_form_label_public'] = 'Public warning';
$language['warn_form_desc_public'] = 'Shows the reason under the post, the way a public ban notice does.';
$language['warn_form_submit'] = 'Warn';

// Ban table.
$language['ban_admin_title'] = 'Bans';
$language['ban_admin_heading'] = 'Bans (%1$s)';
$language['ban_admin_empty'] = 'There are no bans here.';
$language['ban_widget_label'] = 'Ban';
$language['ban_control_title'] = 'Ban this user';
$language['ban_revoke_selected'] = 'Revoke selected';
$language['ban_revoke_this'] = 'Revoke this ban';
$language['ban_view_link'] = 'View';
$language['ban_row_has_appeal'] = 'appealed';
$language['ban_ip_hidden'] = '(hidden)';
$language['ban_filed_by_system'] = 'system';
$language['ban_type_ban'] = 'Ban';
$language['ban_type_warning'] = 'Warning';
$language['ban_scope_global'] = 'Global';
$language['ban_scope_unknown'] = '(unknown board)';
$language['ban_status_active'] = 'Active';
$language['ban_status_expired'] = 'Expired';
$language['ban_status_revoked'] = 'Revoked';
$language['ban_status_revoked_by'] = 'Revoked by %1$s';
$language['ban_seen_never'] = 'Not seen';
$language['ban_seen_at'] = 'Seen %1$s';
$language['ban_seen_no_cookies'] = 'Seen %1$s (cookies disabled)';
$language['ban_expires_in'] = '%1$s (%2$s left)';
$language['ban_expires_never_warning'] = 'Warnings do not expire.';
$language['ban_token_not_tied'] = 'Not tied to a browser';

$language['ban_th_ip'] = 'IP address';
$language['ban_th_board'] = 'Board';
$language['ban_th_filed_by'] = 'Banned by';
$language['ban_th_filed_at'] = 'Banned';
$language['ban_th_duration'] = 'Duration';
$language['ban_th_reason'] = 'Reason';
$language['ban_th_post'] = 'Post';
$language['ban_th_seen'] = 'Seen';
$language['ban_th_status'] = 'Status';

// Single ban page.
$language['ban_view_title'] = 'Ban #%1$s — %2$s';
$language['ban_view_back'] = 'Back to bans';
$language['ban_view_heading_details'] = 'The ban';
$language['ban_view_label_preview'] = 'Post';
$language['ban_post_unavailable'] = 'The post this ban was filed on is no longer available.';
$language['ban_view_label_type'] = 'Type';
$language['ban_view_label_expires'] = 'Expires';
$language['ban_view_label_token'] = 'Browser';
$language['ban_view_label_revoked'] = 'Revoked';
$language['ban_view_heading_appeals'] = 'Appeals';
$language['ban_view_no_appeals'] = 'This ban has not been appealed.';

// Filters.
$language['ban_filter_summary'] = 'Filter bans';
$language['ban_filter_label_board'] = 'Boards';
$language['ban_filter_label_status'] = 'Status';
$language['ban_filter_label_kind'] = 'Type';
$language['ban_filter_label_checkpoints'] = 'Blocks';
$language['ban_filter_label_general'] = 'General';
$language['ban_filter_placeholder_general'] = 'Address, reason or staff name';
$language['ban_filter_label_ip'] = 'IP address';
$language['ban_filter_placeholder_ip'] = 'Exact address or pattern';
$language['ban_filter_label_token'] = 'Browser';
$language['ban_filter_placeholder_token'] = 'Token hash';
$language['ban_filter_label_reason'] = 'Reason';
$language['ban_filter_label_staff'] = 'Filed by';
$language['ban_filter_label_ban_id'] = 'Ban ID';
$language['ban_filter_label_post'] = 'Post No.';
$language['ban_filter_label_date_after'] = 'Filed from';
$language['ban_filter_label_date_before'] = 'Filed to';
$language['ban_filter_submit'] = 'Filter';
$language['ban_filter_reset'] = 'Reset';
$language['ban_filter_kind_all'] = 'Any';
$language['ban_filter_kind_ban'] = 'Bans';
$language['ban_filter_kind_warning'] = 'Warnings';
$language['ban_filter_kind_mute'] = 'Mutes';
$language['ban_filter_status_all'] = 'All';
$language['ban_filter_status_active'] = 'Active';
$language['ban_filter_status_expired'] = 'Expired';
$language['ban_filter_status_revoked'] = 'Revoked';
$language['ban_filter_status_appealed'] = 'Awaiting appeal';

// Appeal queue.
$language['ban_appeal_nav'] = 'Ban appeals';
$language['ban_appeal_nav_title'] = 'Review ban appeals';
$language['ban_appeal_queue_title'] = 'Ban appeals';
$language['ban_appeal_queue_empty'] = 'There are no appeals here.';
$language['ban_appeal_heading_queue'] = 'Appeals (%1$s)';
$language['ban_appeal_back_to_bans'] = 'Back to bans';
$language['ban_appeal_th_ban'] = 'Ban';
$language['ban_appeal_th_appellant'] = 'Appealed from';
$language['ban_appeal_th_filed'] = 'Filed';
$language['ban_appeal_th_actions'] = '';
$language['ban_appeal_ban_reason_tag'] = 'Banned for:';
$language['ban_appeal_filter_pending'] = 'Awaiting review';
$language['ban_appeal_filter_actioned'] = 'Decided';
$language['ban_appeal_filter_all'] = 'All';
$language['ban_appeal_label_note'] = 'Note to the user';
$language['ban_appeal_desc_note'] = 'Shown to them on their ban page. Optional.';
$language['ban_appeal_label_reduce'] = 'Reduce to';
$language['ban_appeal_desc_reduce'] = 'Approving with a duration here shortens the ban to it instead of lifting it. Leave blank to lift.';
$language['ban_appeal_placeholder_note'] = 'Why the appeal was approved or denied.';
$language['ban_appeal_placeholder_reduce'] = '1d';
$language['ban_appeal_approve'] = 'Approve selected';
$language['ban_appeal_deny'] = 'Deny selected';
$language['ban_appeal_approve_one'] = 'Approve this appeal';
$language['ban_appeal_deny_one'] = 'Deny this appeal';
$language['ban_appeal_heading_decide'] = 'Decide this appeal';
$language['ban_appeal_heading_decide_selected'] = 'Decide the ticked appeals';
$language['ban_appeal_desc_decision'] = 'Approving lifts the ban, or shortens it if a duration is given. Denying leaves it as it is and lets them try again once the cooldown has passed.';
$language['ban_appeal_view_title'] = 'Appeal #%1$s';
$language['ban_appeal_back_to_queue'] = 'Back to appeals';
$language['ban_appeal_heading_appeal'] = 'The appeal';
$language['ban_appeal_heading_ban'] = 'The ban it argues with';
$language['ban_appeal_label_status'] = 'Status';
$language['ban_appeal_label_reason'] = 'Their appeal';
$language['ban_appeal_label_decided_by'] = 'Decided by';
$language['ban_appeal_no_reason'] = 'They wrote nothing.';
$language['ban_appeal_error_appeal_not_found'] = 'That appeal could not be found.';

// Errors.
$language['ban_error_unknown_action'] = 'Unknown ban action';
$language['ban_error_not_found'] = 'That ban could not be found.';
$language['ban_error_no_ip'] = 'Enter an IP address to ban.';
$language['ban_error_no_duration'] = 'Enter a duration, or tick Permanent.';
$language['ban_error_zero_on_edit'] = 'A ban that has already been filed cannot be turned into a warning. Revoke it and file a warning instead.';
$language['ban_error_cannot_ban'] = 'You are not allowed to ban users';
$language['ban_error_cannot_revoke'] = 'You are not allowed to revoke bans';
$language['ban_appeal_error_cannot_view'] = 'You are not allowed to see ban appeals';
$language['ban_appeal_error_cannot_action'] = 'You are not allowed to decide ban appeals';

// Action log.
$language['ban_log_scope_global'] = 'from all boards';
$language['ban_log_scope_board'] = 'from this board';
$language['ban_log_warned'] = 'Warned %1$s';
$language['ban_log_banned'] = 'Banned %1$s %2$s for %3$s';
$language['ban_log_banned_permanent'] = 'Permanently banned %1$s %2$s';
$language['ban_log_for_post'] = 'for post No.%1$s';
$language['ban_log_revoked'] = 'Revoked the ban on %1$s (#%2$s)';
$language['ban_log_appeal_approved'] = 'Approved %1$s ban appeal(s), lifting the bans';
$language['ban_log_appeal_reduced'] = 'Approved %1$s ban appeal(s), reducing the bans to %2$s';
$language['ban_log_appeal_denied'] = 'Denied %1$s ban appeal(s)';

// module/adminBan/config.php
$language['config_label_modules.adminBan.DEFAULT_BAN_MESSAGE'] = 'Default public ban message';
$language['config_desc_modules.adminBan.DEFAULT_BAN_MESSAGE'] = 'HTML appended to a post when a ban is filed as public. Leave blank for the built-in banhammer notice. Write {$BAN_IMAGE} where the hammer image should go.';
$language['config_label_modules.adminBan.SHOW_BANNED_POST'] = 'Show the post on the ban page';
$language['config_desc_modules.adminBan.SHOW_BANNED_POST'] = 'Show a banned user the post their ban was filed on, files and all, even once it has been deleted.';
$language['config_label_modules.adminBan.ENABLE_APPEALS'] = 'Accept ban appeals';
$language['config_desc_modules.adminBan.ENABLE_APPEALS'] = 'Let banned users argue their case from the ban page, into a queue staff work through.';
$language['config_label_modules.adminBan.APPEAL_MAX_LENGTH'] = 'Ban appeal length limit';
$language['config_desc_modules.adminBan.APPEAL_MAX_LENGTH'] = 'Maximum number of characters an appeal may run to.';
$language['config_label_modules.adminBan.APPEAL_COOLDOWN_HOURS'] = 'Ban appeal cooldown';
$language['config_desc_modules.adminBan.APPEAL_COOLDOWN_HOURS'] = 'How many hours after a denied appeal before the same ban may be appealed again. 0 allows an immediate retry.';
$language['config_label_modules.adminBan.ENABLE_JS_BAN_CHECK'] = 'Tell banned users on the page';
$language['config_desc_modules.adminBan.ENABLE_JS_BAN_CHECK'] = 'Have the page ask whether the visitor is banned and say so above the post form, instead of waiting for them to write a post. Also what plants the marker cookie.';
$language['config_label_modules.adminBan.BAN_MARKER_COOKIE'] = 'Ban marker cookie';
$language['config_desc_modules.adminBan.BAN_MARKER_COOKIE'] = 'Name of the cookie a banned browser is marked with, set for the whole domain so every board sees it. Blank turns the marker off.';
$language['config_label_modules.adminBan.BAN_MARKER_URL'] = 'Ban marker page';
$language['config_desc_modules.adminBan.BAN_MARKER_URL'] = 'The page loaded in a hidden frame to plant that cookie. Blank uses static/html/yay.html. It must be served from your own domain, so set this by hand if static files come from somewhere else.';

// Mutes: the short automatic bans the janitor tools and spam filter file in bulk.
$language['ban_type_mute'] = 'Mute';
$language['ban_status_muted'] = 'Muted';
$language['ban_duration_mute'] = 'Mute (%1$s)';

// Filtering the table down to one address.
$language['ban_ip_filter_title'] = 'Show every ban on this address';
$language['ban_filter_showing_ip'] = 'Showing bans on %1$s.';
$language['ban_filter_clear_ip'] = 'show all';

// Editing a ban, and the three reasons a ban carries.
$language['ban_form_submit_edit'] = 'Save changes';
$language['ban_log_edited'] = 'Edited the ban on %1$s (#%2$s)';

$language['ban_form_label_private_reason'] = 'Staff note';
$language['ban_form_desc_private_reason'] = 'Only ever shown on these pages. The banned user never sees it.';
$language['ban_view_label_public_reason'] = 'Public notice';
$language['ban_view_label_private_reason'] = 'Staff note';
$language['ban_private_reason_tag'] = 'Staff:';
$language['ban_public_reason_none'] = 'Nothing shown on the post.';
$language['ban_private_reason_none'] = 'No staff note.';

// Refusing appeals, per ban.
$language['ban_form_label_reject_appeals'] = 'Reject appeals';
$language['ban_form_desc_reject_appeals'] = 'This ban cannot be appealed. Leave unticked to let them appeal it.';
$language['ban_view_label_appeals'] = 'Appeals';
$language['ban_appeals_accepted'] = 'Can be appealed';
$language['ban_appeals_refused'] = 'Appeals refused';
$language['ban_appeal_error_refused'] = 'This ban cannot be appealed.';

// cssHax module
$language['theme_exists'] = 'This thread already has a theme.';
$language['theme_not_found'] = 'Theme not found.';

// threadMod module
$language['config_label_modules.threadMod.OWNER_CAPCODE_TEXT'] = 'Thread owner capcode text';
$language['config_desc_modules.threadMod.OWNER_CAPCODE_TEXT'] = 'Drawn after "##" on posts the thread owner signs by typing "## OP" or ticking the box.';
$language['config_label_modules.threadMod.MOD_CAPCODE_TEXT'] = 'Thread mod capcode text';
$language['config_desc_modules.threadMod.MOD_CAPCODE_TEXT'] = 'Drawn after "##" when a granted thread mod signs with "## OP".';
$language['config_label_modules.threadMod.MAX_DELETIONS_PER_THREAD'] = 'Max OP deletions per thread';
$language['config_desc_modules.threadMod.MAX_DELETIONS_PER_THREAD'] = 'How many replies the owner and mods may hide in one thread. 0 means no limit.';
$language['config_label_modules.threadMod.ALLOW_PASSWORD_OWNERSHIP'] = 'Accept the post password as proof of ownership';
$language['config_desc_modules.threadMod.ALLOW_PASSWORD_OWNERSHIP'] = 'Besides the browser token, the opening post\'s password (cookie or typed) identifies the owner. Off means token only.';
$language['config_label_modules.threadMod.PostMenu.threadModUndo'] = 'Staff menu: undo OP deletion';
$language['config_label_modules.threadMod.PostMenu.threadModUndoAll'] = 'Staff menu: restore all OP-deleted replies';
$language['config_label_modules.threadMod.PostMenu.threadModStrip'] = 'Staff menu: disable OP tools';

$language['threadmod_checkpoint_label'] = 'Thread moderation (OP tools)';
$language['threadmod_log_type_delete'] = 'OP deletion';
$language['threadmod_log_type_undo'] = 'OP deletion undone';
$language['threadmod_log_type_grant'] = 'Thread mod granted';
$language['threadmod_log_type_revoke'] = 'Thread mod revoked';
$language['threadmod_log_type_transfer'] = 'Thread ownership transferred';
$language['threadmod_log_type_claim'] = 'Thread claimed by password';
$language['threadmod_log_type_override'] = 'OP moderation overridden by staff';
$language['threadmod_log_delete'] = 'No.%d hidden by thread %s in thread No.%d';
$language['threadmod_log_undo'] = 'No.%d revealed by thread %s in thread No.%d';
$language['threadmod_log_grant'] = 'Thread mod given to the author of No.%d in thread No.%d';
$language['threadmod_log_revoke'] = 'Thread mod revoked from browser %s in thread No.%d';
$language['threadmod_log_claim'] = 'Thread No.%d claimed with its post password; its opening post now carries the claiming browser\'s token';
$language['threadmod_log_transfer'] = 'Thread ownership transferred to the author of No.%d in thread No.%d';
$language['threadmod_log_staff_undo'] = 'Lifted OP deletion of No.%d';
$language['threadmod_log_staff_undo_all_one'] = 'Lifted 1 OP deletion in thread No.%d';
$language['threadmod_log_staff_undo_all'] = 'Lifted %d OP deletions in thread No.%d';
$language['threadmod_log_stripped'] = 'Disabled OP tools in thread';
$language['threadmod_log_unstripped'] = 'Enabled OP tools in thread';

$language['threadmod_deleted_by_owner'] = 'This post was deleted by OP';
$language['threadmod_deleted_by_mod'] = 'This post was deleted by a thread mod';
$language['threadmod_deleted_by_token'] = 'Hidden by browser %s';
$language['deleted_stub_user'] = 'This post was deleted by the user';
$language['deleted_stub_staff'] = 'This post was deleted by staff';
$language['deleted_stub_notice'] = 'This thread has %1$s deleted %2$s.';
$language['deleted_stub_view'] = 'View';
$language['deleted_stub_hide'] = 'Hide';
$language['threadmod_tools'] = 'Thread tools';
$language['threadmod_delete'] = 'Delete as OP';
$language['threadmod_undo'] = 'Undo OP deletion';
$language['threadmod_grant'] = 'Give thread mod';
$language['threadmod_revoke'] = 'Revoke';
$language['threadmod_transfer'] = 'Transfer ownership';
$language['threadmod_staff_undo'] = 'Undo OP deletion';
$language['threadmod_staff_undo_all'] = 'Restore all OP-deleted replies';
$language['threadmod_strip'] = 'Disable OP tools';
$language['threadmod_unstrip'] = 'Enable OP tools';
$language['threadmod_strip_indicator'] = '[OP tools off]';

$language['threadmod_capcode_refused'] = 'Only the thread OP and its mods may sign as "## %s".';
$language['threadmod_staff_capcode_refused'] = 'You may not sign as "## %s".';
$language['threadmod_not_allowed'] = 'Your thread role does not allow that.';
$language['threadmod_not_a_mod_of_thread'] = 'You are not the OP or a mod of this thread.';
$language['threadmod_cap_reached'] = 'The limit of OP deletions for this thread has been reached.';
$language['threadmod_post_not_found'] = 'Post not found.';
$language['threadmod_not_deleted'] = 'That post is not hidden.';
$language['threadmod_not_a_mod'] = 'That browser is not a mod of this thread.';
$language['threadmod_not_a_thread'] = 'Select a thread.';
$language['threadmod_no_token'] = 'That poster kept no browser token, so thread mod cannot be tied to them.';
$language['threadmod_wrong_password'] = 'That is not the thread\'s password.';
$language['threadmod_stripped'] = 'OP tools are switched off for this thread.';
$language['threadmod_unknown_action'] = 'Unknown action.';

$language['threadmod_deleted'] = 'No.%d hidden.';
$language['threadmod_undeleted'] = 'No.%d revealed.';
$language['threadmod_granted'] = 'The author of No.%d is now a thread mod.';
$language['threadmod_revoked'] = 'Thread mod revoked.';
$language['threadmod_transferred'] = 'The thread now belongs to the author of No.%d.';
$language['threadmod_claimed'] = 'You are recognised as the OP of this thread.';

$language['threadmod_tools_title'] = 'Thread tools for No.%d';
$language['threadmod_you_are_owner'] = 'You own this thread.';
$language['threadmod_you_are_mod'] = 'You are a mod of this thread.';
$language['threadmod_you_are_nobody'] = 'This browser is not known to this thread.';
$language['threadmod_password_label'] = 'Password';
$language['threadmod_password_desc'] = 'The password you posted the thread with.';
$language['threadmod_password_optional'] = 'Only needed if this browser did not post the thread.';
$language['threadmod_claim_button'] = 'Prove ownership';
$language['threadmod_form_post'] = 'Post';
$language['threadmod_form_action'] = 'Action';
$language['threadmod_form_pick'] = 'Choose a reply';
$language['threadmod_form_preview'] = 'Preview';
$language['threadmod_option_hidden'] = '(deleted by OP)';
$language['threadmod_count'] = '%d hidden so far';
$language['threadmod_count_capped'] = '%d of %d hidden';
$language['threadmod_roster_title'] = 'Thread mods';
$language['threadmod_roster_empty'] = 'No thread mods yet.';
$language['threadmod_role_owner'] = 'Owner';
$language['threadmod_role_mod'] = 'Mod';
$language['threadmod_th_role'] = 'Role';
$language['threadmod_th_from'] = 'From post';
$language['threadmod_th_since'] = 'Since';
$language['threadmod_th_browser'] = 'Browser';
$language['threadmod_confirm_delete'] = 'Hide No.%d as the thread OP?';
$language['threadmod_confirm_undo'] = 'Reveal No.%d?';
$language['threadmod_confirm_grant'] = 'Give thread mod to the author of No.%d?';
$language['threadmod_confirm_transfer'] = 'Transfer the thread to the author of No.%d?';
$language['threadmod_confirm_button'] = 'Confirm';
$language['threadmod_back'] = 'Back to thread';

$language['edit_log_type'] = 'Post edited';
$language['movethread_log_type'] = 'Thread moved';
$language['ban_log_type_edit'] = 'Ban edited';
$language['ban_log_type_revoke'] = 'Ban revoked';
$language['ban_log_type_appeal'] = 'Ban appeal';
$language['fileban_log_type_trigger'] = 'File ban enforced';
$language['fileban_log_type_manage'] = 'File bans';
$language['perceptual_log_type_trigger'] = 'File ban enforced';
$language['perceptual_log_type_manage'] = 'File bans';
$language['banner_log_type'] = 'Banners';
$language['blotter_log_type'] = 'Blotter';
$language['ads_log_type'] = 'Ads';
$language['sidenav_log_type'] = 'Side navigation';
$language['capcode_log_type'] = 'Capcodes';
$language['report_log_type'] = 'Reports';
$language['pm_log_type'] = 'Private messages';
$language['anonip_log_type'] = 'IP anonymization';
$language['news_log_type_create'] = 'News posted';
$language['news_log_type_edit'] = 'News edited';
$language['news_log_type_delete'] = 'News deleted';
$language['front_page_log_type_create'] = 'Page created';
$language['front_page_log_type_edit'] = 'Page edited';
$language['front_page_log_type_delete'] = 'Page deleted';
$language['front_page_log_type_logo'] = 'Front page logo changed';

// front page news and pages
$language['news_not_found'] = 'That news entry does not exist.';
$language['news_subject_body_required'] = 'A news entry needs a subject and a body.';
$language['news_field_too_long'] = 'Subject, byline and email are limited to %s characters.';
$language['news_body_too_long'] = 'The news entry is too long.';
$language['news_email_invalid'] = 'That email address is not valid.';
$language['front_page_not_found'] = 'That page does not exist.';
$language['front_page_slug_invalid'] = 'A page slug is 1-64 lowercase letters, digits, - or _, and cannot be one of: %s.';
$language['front_page_slug_taken'] = 'Another page already uses the slug "%s".';
$language['front_page_title_invalid'] = 'A page needs a title of up to %s characters.';
$language['front_page_body_too_long'] = 'The page is too long.';
$language['front_nav_news'] = 'News';
$language['front_news_empty'] = 'No news yet.';
$language['front_admin_manage'] = 'Manage front page';
$language['front_admin_denied'] = 'You may not edit the front page.';
$language['front_admin_news'] = 'News';
$language['front_admin_pages'] = 'Pages';
$language['front_admin_new_news'] = 'New news post';
$language['front_admin_edit_news'] = 'Edit news post';
$language['front_admin_new_page'] = 'New page';
$language['front_admin_edit_page'] = 'Edit page';
$language['front_admin_edit'] = 'Edit';
$language['front_admin_subject'] = 'Subject';
$language['front_admin_author'] = 'Author';
$language['front_admin_date'] = 'Date';
$language['front_admin_status'] = 'Status';
$language['front_admin_status_published'] = 'Published';
$language['front_admin_byline'] = 'Byline';
$language['front_admin_byline_hint'] = 'Blank: your account name';
$language['front_admin_email'] = 'Email';
$language['front_admin_body'] = 'Body (HTML)';
$language['front_admin_title'] = 'Title';
$language['front_admin_slug'] = 'Slug';
$language['front_admin_slug_hint'] = 'The ?p= name: lowercase letters, digits, - and _';
$language['front_admin_nav'] = 'Navigation';
$language['front_admin_nav_hint'] = 'Show in the nav bar';
$language['front_admin_nav_order'] = 'Nav order';
$language['front_admin_no_pages'] = 'No pages yet.';
$language['front_admin_published'] = 'Published';
$language['front_admin_published_hint'] = 'Visible to everyone (unticked: a draft only editors see)';
$language['front_admin_save'] = 'Save';
$language['front_admin_delete'] = 'Delete';
$language['front_admin_delete_confirm'] = 'Delete this for good?';
$language['front_admin_preview'] = 'Preview';
$language['front_admin_logo'] = 'Logo';
$language['front_admin_cache'] = 'Cache';
$language['front_admin_cache_rebuild'] = 'Rebuild front page cache';
$language['front_admin_cache_hint'] = 'Users see a cached copy; this drops it so the next view is drawn fresh.';
$language['front_admin_no_logo'] = 'No logo set.';
$language['front_admin_logo_upload'] = 'Upload';
$language['front_admin_logo_hint'] = 'PNG, GIF, JPEG or WebP, up to %s KB.';
$language['front_admin_logo_remove'] = 'Remove logo';
$language['front_admin_logo_remove_confirm'] = 'Remove the logo? The file stays on the server.';
$language['front_logo_missing'] = 'Choose an image to upload.';
$language['front_logo_failed'] = 'The logo could not be saved.';
$language['front_logo_too_big'] = 'The logo can be at most %s KB.';
$language['front_logo_bad_type'] = 'The logo must be a PNG, GIF, JPEG or WebP image.';
$language['front_posts_this_hour'] = 'Posts This Hour: %s';
$language['front_posts_today'] = 'Posts Today: %s';
$language['front_board_list_board'] = 'Board';
$language['front_board_list_description'] = 'Description';
$language['front_board_list_pph'] = 'PPH';
$language['front_board_list_pph_title'] = 'Posts in the last hour';
$language['front_board_list_ppd'] = 'PPD';
$language['front_board_list_ppd_title'] = 'Posts today';
$language['front_board_list_users'] = 'Users';
$language['front_board_list_users_title'] = 'Unique posters in the last 3 days';
$language['front_board_list_posts'] = 'Posts';
$language['front_news_page_title'] = 'News, page %s';
$language['front_news_permalink'] = 'Link to this post';
$language['front_news_by'] = 'by %s';
$language['front_news_draft'] = '(draft)';

// post date hover, filled with a count by relativeTime.js
$language['relative_time_now'] = 'Now';
$language['relative_time_second_one'] = '%s second ago';
$language['relative_time_second_other'] = '%s seconds ago';
$language['relative_time_minute_one'] = '%s minute ago';
$language['relative_time_minute_other'] = '%s minutes ago';
$language['relative_time_hour_one'] = '%s hour ago';
$language['relative_time_hour_other'] = '%s hours ago';
$language['relative_time_day_one'] = '%s day ago';
$language['relative_time_day_other'] = '%s days ago';
$language['relative_time_month_one'] = '%s month ago';
$language['relative_time_month_other'] = '%s months ago';
$language['relative_time_year_one'] = '%s year ago';
$language['relative_time_year_other'] = '%s years ago';

// account management refusals
$language['account_not_found'] = 'That account does not exist.';
$language['account_action_denied'] = 'You can only act on accounts below your own role, and not on your own.';
$language['account_role_denied'] = 'You cannot give that role.';
$language['account_username_taken'] = 'That username is already taken.';
