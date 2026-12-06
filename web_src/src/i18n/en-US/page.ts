/**
 * Page
 */
export default {
  username: 'Username',
  name: 'Name',
  addtime: 'Add Time',
  title: 'Title',
  show: {
    title: 'Single Page Share',
    load_failed: 'Load Failed',
    page_not_found: 'Page Not Found',
    copy_as_markdown: 'Copy as Markdown',
    copy_as_markdown_tooltip: 'Copy page content as Markdown format',
    copy_success: 'Copied',
    copy_failed: 'Copy Failed',
  },
  catalog: 'Catalog',
  level_2_directory: 'Level 2 Directory',
  level_3_directory: 'Level 3 Directory',
  s_number: 'Serial Number',
  s_number_explain: '(Optional) Default is 99, smaller numbers come first',
  history_version: 'History Version',
  new_page: 'New Page',
  edit_page: 'Edit Page',
  delete_page: 'Delete Page',
  copy_page: 'Copy Page',
  clone_page: 'Clone Page',
  page_info: 'Page Info',
  sort_page: 'Sort Pages',
  update_time: 'Update Time',
  update_by_who: 'Updated By',
  page_history_version: 'History Version',
  recover_to_this_version: 'Restore to this version',
  confirm_recover_version: 'Are you sure to restore to this version?',
  load_into_editor: 'Load into editor',
  confirm_load_into_editor: 'This will load this version into the editor (not saved yet). Continue?',
  edit_remark: 'Edit Remark',
  save_success: 'Save Success',
  save_and_notify: 'Save and Notify',
  save_and_publish: 'Save and Publish',
  save_as_draft: 'Save as Draft',
  draft: 'Draft',
  draft_tooltip: 'Draft status, visible only to you',
  save_as_draft_tooltip: 'After saving as draft, this page will be visible only to you, other members cannot view it',
  save_and_publish_tooltip: 'After publishing, this page will be visible to all project members',
  add_from_template: 'Add from Template',
  insert_apidoc_template: 'API Interface Template',
  insert_database_doc_template: 'Data Dictionary Template',
  insert_api_template: 'API Interface Template',
  insert_database_template: 'Data Dictionary Template',
  json_tools: 'JSON Tools',
  format_tools: 'Format Tools',
  json_to_table: 'JSON to Parameter Table',
  beautify_json: 'Beautify JSON',
  sql_to_markdown_table: 'SQL to Markdown Table',
  paste_insert_table: 'Paste Insert Table',
  doc_tools: 'Document Tools',
  attachment: 'Attachment',
  select_catalog: 'Select Catalog',
  notify_content: 'Notification Content',
  notify_content_placeholder: 'Please enter notification content',
  click_to_edit_page_title: 'Click to edit page title',
  input_page_title: 'Please enter page title',
  untitled: 'Untitled',
  save_to_template: 'Save as Template',
  save_as_template: 'Save as Template',
  lock_edit: 'Lock Edit',
  cancel_lock: 'Cancel Lock',
  unlock_edit: 'Unlock Edit',
  locked: 'Locked',
  unlocked: 'Unlocked',
  locking: 'This page is being edited by',
  title_required: 'Page title cannot be empty',
  invalid_json: 'Invalid JSON format',
  json_content: 'JSON Content',
  json_content_placeholder: 'Please enter JSON content',
  table_content: 'Table Content',
  table_content_placeholder: 'Please paste table content (tab-separated)',
  sql_content: 'SQL Content',
  sql_content_placeholder: 'Please enter SQL CREATE TABLE statement',
  sql_to_markdown_table_description: 'You can enter a paragraph of SQL to create a table here (usually starting with CREATE TABLE). The program will automatically insert a table in markdown format according to the SQL to describe the data dictionary of the table',
  mock_config: 'Mock Configuration',
  mock_url: 'Mock URL',
  mock_url_placeholder: 'Please enter Mock API address',
  mock_response: 'Mock Response',
  mock_response_placeholder: 'Please enter Mock response content',
  mock_response_tips:
    `This is the return result of the Mock interface. You can directly edit/paste a JSON string here. Placeholders without arguments from a fixed whitelist (e.g. {'@'}cname, {'@'}datetime, {'@'}uuid) in string values are replaced with random values; anything else is returned as-is. After entering, click save, and the Mock address will be automatically generated.`,
  mock_url_and_path: 'Mock Url and Path',
  mock_error_invalid_json:
    'The mock template must be a valid JSON object, array or non-empty string (the top level cannot be a number, true/false, null or an empty string)',
  mock_error_too_large: 'The mock template is too large (max 256KB)',
  mock_error_too_many_placeholders: `Too many {'@'}placeholders in the mock template (max 10000)`,
  mock_match_mode: 'Match Mode',
  mock_exact_match: 'Exact Match',
  mock_regex_match: 'Regex',
  mock_regex_invalid: 'Invalid regex syntax',
  mock_regex_tips: 'Regex matching takes effect when exact match misses, in creation order',
  help_document: 'Help Documentation',
  beautify_success: 'Beautified successfully',
  json_format_error: 'JSON format error, please check',
  please_input_content: 'Please enter content first',
  please_save_page_first: 'Please save page first',
  copy_of: 'Copy of {title}',
  fetch_content_failed: 'Failed to fetch page content',
  item_id_required: 'Item ID cannot be empty',
  catalog_selected: 'Catalog selected',
  restore_success: 'Restore successful',
  document_tools: 'Document Tools',
  more_templ: 'More Templates',
  my_template: 'My Template',
  item_template: 'Share to This Item Template',
  select_template: 'Select Template',
  // Additional page keys
  minimize: 'Minimize',
  finish: 'Finish',
  params: 'Parameters',
  clear: 'Clear',
  result: 'Result',
  // Template related
  save_to_templ: 'Save as Template',
  saved_templ_list: 'Saved template list',
  cur_page_content: 'Current latest version',
  overview: 'Preview',
  save_templ_title: 'Please set a title for the template to be saved',
  save_templ_text: 'Template saved successfully. You can click "More Templates" button when creating or editing a page in the future to use your saved templates',
  // Version comparison
  version_comparison: 'Version Comparison',
  side_by_side: 'Side by Side',
  inline: 'Inline',
  welcome_use_showdoc: 'Welcome to ShowDoc!',
  templ_list: 'Template List',
  templ_title: 'Template Title',
  no_templ_text: 'You haven\'t saved any templates yet. You can click "Save" button on the right of "Save" when editing a page and select "Save as Template" from the dropdown menu. After saving page content as a template, you can use your previously saved templates when creating or editing a page next time. If you want to use templates shared by others, you can switch to the "Templates Shared to This Item" tab to view',
  save_time: 'Save Time',
  insert_templ: 'Insert This Template',
  delete_templ: 'Delete Template',
  // Tool tips
  paste_insert_table_tips: 'You can copy tables from web pages or excel and paste them here. After pasting and confirming, the program will automatically convert the source table to markdown format. Note: After copying from excel, please right-click and paste as plain text. Otherwise, it will be uploaded as an image.',
  http_test_api: 'Online Test API',
  beautify_json_description: 'Please paste a piece of json, and the program will automatically display it in a beautiful format',
  json_to_table_description: 'Please paste a piece of json, and the program will automatically parse the json and generate a parameter table. This function is suitable for quickly writing API document return parameter tables',
  // AI related
  ai_assistant: 'AI Assistant',
  ai_input_area: 'Input Area',
  ai_output_area: 'Output Area',
  ai_input_placeholder: 'You can enter a description here to tell the AI what you want to generate, and you can see the results in the output area on the right. For more usage instructions, click the help button below',
  ai_output_placeholder: ' ',
  ai_generate: 'Generate',
  ai_help_url: 'https://www.showdoc.com.cn/p/b910aa406c168054994aa9250a23e398',
  ai_help_text: 'Help Documentation',
  ai_insert_to_editor: 'Insert to Editor',
  ai_generate_failed: 'AI generation failed',
  // Template related supplements
  template_list: 'Template List',
  template_content_preview: 'Template Content Preview',
  input_template_title: 'Please enter template title',
  template_title_required: 'Template title cannot be empty',
  share_template: 'Share to Project',
  share_template_tips: 'After checking, the template can be shared to other projects for use by other members',
  share_to_items: 'Share to Items',
  share_template_to_items: 'Share Template to Items',
  select_items_to_share: 'Select items to share',
  no_items_to_share: 'No items available to share',
  insert_template: 'Insert Template',
  share_to_these_items: 'Share to These Items',
  share_items_tips: 'Members of the shared project can see this template',
  no_my_template_text: 'You haven\'t saved any templates yet',
  no_item_template_text: 'No shared templates in this project yet',
  sharer: 'Sharer',
  // Lock and draft related
  unsaved_draft: 'Unsaved draft',
  recover_draft_confirm: 'Detected a locally saved draft (time: {time}), restore it?',
  save: 'Save',
  lock: 'Lock',
  unlock: 'Unlock',
  lock_success: 'Lock successful',
  unlock_success: 'Unlock successful',
  page_id_required: 'Page ID cannot be empty',
  operation_failed: 'Operation failed',
  save_template_success: 'Template saved successfully',
  attachments: 'Attachments',
  paste_html_tips: 'Detected clipboard content is rich text format, convert to Markdown?',
  past_html_markdown: 'Try HTML to markdown',
  past_html_text: 'Paste plain text',
  upload_failed: 'Upload failed',
  upload_image_failed: 'Image upload failed',
  // Notification related supplements
  input_update_remark: 'Please enter modification remark',
  click_to_edit_member: 'Click here to edit the notification member list for this page',
  cur_setting_notify: 'Currently set to notify',
  people: 'people',
  notify_tips1: 'People on the notification list will receive a reminder when the current page is modified, along with the modification remark',
  add_single_member: 'Add Single Member',
  add_all_member: 'Add All Project Members at Once',
  notify_add_member_tips1: 'You can only select members from project members. If the person you want to add is not in the drop-down option, please contact the project administrator to add members to the project or the corresponding bound team.',
  refresh_member_list: 'Refresh Member List',
  edit_notify_member: 'Edit Notification Members',
  select_or_search_member: 'Please select or search',
  select_member_first: 'Please select a member first',
  no_member_to_add: 'No members to add',
  // Sorting related (deprecated, keep text)
  sort_pages_tips: 'Drag to adjust page order',
  // Lock related
  lock_edit_tips: 'After locking, others will not be able to edit this page until you unlock or it automatically unlocks after timeout',
  // Template content
  api_template: `### API Description

**API Address:** \`/api/xxx\`

**Request Method:** \`GET\` / \`POST\`

**Request Parameters:**

| Parameter Name | Type | Required | Description |
|----------------|------|----------|-------------|
| id | int | Yes | ID |
| name | string | No | Name |

**Response Parameters:**

| Parameter Name | Type | Description |
|----------------|------|-------------|
| code | int | Status code |
| msg | string | Message |
| data | object | Data |

**Response Example:**
\`\`\`json
{
  "code": 0,
  "msg": "success",
  "data": {}
}
\`\`\``,
  database_template: `### Database Description

**Table Name:** \`table_name\`

**Table Description:** Description of the table

**Field Description:**

| Field Name | Type | Required | Default | Description |
|------------|------|----------|---------|-------------|
| id | int(11) | Yes | Auto increment | Primary Key ID |
| name | varchar(255) | No | '' | Name |
| created_at | datetime | Yes | current_timestamp | Creation Time |

**Indexes:**
- PRIMARY KEY (\`id\`)
- INDEX \`idx_name\` (\`name\`)`,
  // Attachment related
  filehub: 'File Hub',
  from_filehub: 'From File Hub',
  file_name: 'File Name',
  insert: 'Insert',
  no_attachments: 'No attachments',
  fetch_attachments_failed: 'Failed to fetch attachment list',
  insert_success: 'Insert successful',
  filter_all: 'All',
  filter_file: 'Files',
  filter_image: 'Images',
  file_size_tips: 'File size should be less than 20M',
  import_file_tips2: 'Click or drag files here to upload',
  batch_upload_support: 'Support batch upload',
  upload_queue_files: 'Files to upload ({count})',
  file_waiting: 'Waiting',
  file_uploading: 'Uploading',
  file_upload_success: 'Upload Success',
  file_upload_failed: 'Upload Failed',
  upload_progress: 'Upload Progress',
  clear_queue: 'Clear Queue',
  batch_upload_complete: 'Batch upload completed',
  upload_success_count: 'Successfully uploaded {count} files',
  upload_failed_count: '{count} failed',
  bind_success: 'Bind successful',
  bind_failed: 'Bind failed',
  select: 'Select',
  // Interface List View
  interface_list_view: 'Interface List View',
  search_interface: 'Search Interface',
  catalog_path: 'Catalog Path',
  view: 'View',
  root_catalog: 'Root',
}

