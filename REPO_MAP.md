# Repo map

Backend of the Kokonotsuba imageboard engine, cloned into the web root. Boards live in
`boards/{identifier}/` (created at install, not in the repo). Rules: `CLAUDE.md`. Read this before
scanning the tree: it names the file for most questions. `python3 ~/.claude/tools/where.py <symbol>`
finds a class or function's line range.

| Folder | What it holds |
|---|---|
| `bootstrap/` | Only `background.php`, the context a background task boots in; the boot itself is `code/Kokonotsuba/kernel/` |
| `code/Kokonotsuba/` | Core application, `Kokonotsuba\` namespace, one directory per concern (table below) |
| `code/Puchiko/` | Low-level utility functions (`Puchiko\` namespace) and the background-task classes (table below) |
| `configs/` | Editable config schema and defaults, one file per group, built with `_fieldTypes.php` helpers |
| `global/` | `globalconfig.php` (board-immutable settings, tracked) and `siteSettings.php` (per install, untracked) |
| `migrations/` | Core schema and data migrations, run by `Utilities/migrate-cli.php` |
| `module/` | One directory per feature module (catalog below), each with its own `CLAUDE.md` where it has rules |
| `static/` | js, css, image, audio, html; deployed separately, referenced via `STATIC_URL` |
| `templates/` | `admin/`, `frontpage/` (site front page), `global/` (blocks shared by themes) and the board themes `kokoimg`, `kokotxt`, `kokotxtreply`, `kokoflash` (no REPLY.tpl) |
| `tests/` | `run.php` unit harness over `unit/`, `fuzz.php` over `fuzz/`, `integration/` (direct-run DB scripts), `stress/`, `browser/`, `js/`, `framework/` (TestCase, Fuzzer, in-memory repos), `fixtures/` |
| `Utilities/` | `*-cli.php` scripts run with `php` outside the web request (list below) |

Root files: `koko.php` board front controller; `index.php` requires `frontPage.php`, the site front
page controller; `install.php` installer, deleted after use; `autoload.php`; `paths.php`
(`getTableName()`, `getDatabaseSettings()`); `tables.php` (logical to real table names);
`databaseSettings.php` (credentials, untracked, copied from `databaseSettings.example.php`).

## Where do I find X

- Boot and the DI container wiring: `code/Kokonotsuba/kernel/kernel.php` and `kernel/providers/`
- Mode dispatch and route classes: `code/Kokonotsuba/routers/modeHandler.php`, the mode table `routers/routeTable.php` (front page: `routers/frontPageRouteTable.php`), `code/Kokonotsuba/routers/routes/`
- Every board of the install: `code/Kokonotsuba/board/boardRegistry.php`, built by `kernel/providers/boardListProvider.php` and held in the container as `boardRegistry` (`boardRegistry::current()` where there is no container). Boards resolve their own config on first use
- Config resolution: `code/Kokonotsuba/config/`; schema files in `configs/` and `module/{name}/config.php`
- Repositories and the PDO wrapper: `code/Kokonotsuba/database/`
- Module engine, hook dispatcher, listener traits: `code/Kokonotsuba/module_classes/` (`traits/listeners/`)
- Post storage, text formats, markers: `code/Kokonotsuba/post/`; rendering: `code/Kokonotsuba/renderers/`
- Posting (`mode=regist`): `code/Kokonotsuba/routers/routes/registRoute.php`; validation `post/postValidator.php`
- Page drawing and static rebuilds: `code/Kokonotsuba/board/board.php`, `board/boardRebuilder.php`
- Bans, checkpoints, appeals: `code/Kokonotsuba/ban/`; the ban admin UI: `module/adminBan/`
- Roles and policies: `code/Kokonotsuba/userRole.php`, `code/Kokonotsuba/policy/`; login throttling: `code/Kokonotsuba/log_in/`
- Language strings: `code/Kokonotsuba/lang/en_US.php` (also `es_ES`, `fr_FR`, `ja_JP`, `tr_TR`, `zh_CN`, `zh_TW`); add new keys to `en_US` first
- Thread fragment cache: `code/Kokonotsuba/cache/thread_fragment/`; thumbnails: `code/Kokonotsuba/thumb/`
- Installer logic and the nginx rule generator: `code/Kokonotsuba/install/`
- Action log types and references: `code/Kokonotsuba/action_log/`
- Site front page: `frontPage.php`, `code/Kokonotsuba/front_pages/`, `kernel/providers/frontPageProvider.php`, `templates/frontpage/`, module parts in `module/{name}/moduleFront.php`
- JSON API: `koko.php?mode=api&apiEndpoint=board|thread&endpointPage=...` → `routes/jsonApiRoute.php` → `code/Kokonotsuba/api/boardApi.php`, `threadApi.php`; also `module/postApi/`
- Procedural helpers: `code/Kokonotsuba/libraries/lib_*.php` and HTML partials in `libraries/html/`; generic ones in `code/Puchiko/`
- Module front-end JS: `static/js/module/{name}.js`; widget menus: `static/js/postWidget.js`, `static/js/attachmentWidget.js`

## code/Kokonotsuba/

| Path | Holds |
|---|---|
| `account/` | Staff accounts: `accountRepository`, `accountService`, `staffAccount`, `staffAccountFromSession` |
| `action_log/` | `actionLoggerService`/`Repository`, `actionType` enum, `actionTypeRegistry`, `actionLogPostLinks` |
| `api/` | `boardApi`, `threadApi` (reached through `mode=api`) |
| `background/` | `rebuildBoardsTask` (task id `rebuild_boards`), `backgroundBoardContext` |
| `ban/` | `banService`, `banRepository`, `banCheckpoint` enum, `ipPatternMatcher`, `visitorTokenSigner`, `legacyBanImporter` |
| `board/` | `board`, `boardRebuilder`, `boardRegistry`, `boardService`/`Repository`, `boardCreator`, `boardPostNumbers`, `overboardBoardFilter`; `import/` pixmicat and vichan importers |
| `cache/` | `path_cache/` (board path cache), `thread_fragment/` (`threadFragmentCache`, `threadFragments::forget*`, hit counter) |
| `capcode_backend/` | `capcodeRepository`, `capcodeService` |
| `config/` | `configService`, `configRepository`, `configSchema`, `siteSettings`, legacy config importers |
| `containers/` | `appContainer`, `moduleEngineContext` (`boardDiContainer`, `routeDiContainer` are unused) |
| `cookie/` | `cookieService`, `cookieDomain` |
| `database/` | `baseRepository`, `databaseConnection`, `transactionManager`, repository traits, `query/` (builder), `filter/` (filter rules) |
| `debug/`, `profiler/` | `requestMetrics`, `requestProfiler`; `excimerProfiler` |
| `error/` | `BoardException`, `softErrorHandler` (error page and exit) |
| `file/` | Uploads: `fileFromUpload`, `file`, `postFileUploadController`, `thumbnail` |
| `front_pages/` | Site front page: `frontPageService`/`Repository`/`Renderer`/`Cache`/`Links`, `frontAdminRenderer`, `frontLogoService` |
| `install/` | `installer`, `installerPage`, `webServerRules`, `systemRequirements`, `exposureProbe`, `configFileWriter` |
| `interfaces/` | `IBoard`, `IModule`, `ILogger`, `MethodInterceptor` |
| `ip/` | `IPAddress`, `IPValidator`, `ipAnonymizer` |
| `kernel/` | `kernel` (`loadLibraries`, `bootWeb`, `bootBoard`, `bootFrontPage`, `run`), `databaseHandles`, `providers/` |
| `lang/` | `LanguageLoader` and one file per locale |
| `libraries/` | Procedural `lib_*.php` (admin, attachment, common, database, file, filter, post, query, rebuild, template, tripcode, ...) and `html/` partials (pagers, forms, configForm, massModerate) |
| `logger/` | `SimpleLogger`, `NopLogger`, `LoggerInterceptor` |
| `log_in/` | `adminLoginController`, `authenticationHandler`, `loginSessionHandler`, `loginAttempt*` |
| `migrations/` | The migration engine: `migrationRunner`, `migrationLedger`, `schemaBuilder`, `tableBlueprint`, `tableAlter`, `schemaInspector` |
| `module_classes/` | `moduleEngine`, `hookDispatcher`, `abstractModule*`, `moduleContext`, `frontModuleEngine`, `moduleStylesheets`, `traits/` |
| `news/` | Front page news: `newsService`, `newsRepository`, `newsEntry` |
| `policy/` | `policyBase`, `postPolicy`, `postRenderingPolicy`, `accountPolicy`, `frontPagePolicy` |
| `post/` | `Post`, `postService`, `postRepository`, `postValidator`, `postRegistData`, `textFormat`, `commentMarker`, `postSearch*`; `attachment/`, `deletion/`, `helper/` (agingHandler, thumbnailCreator, webhookDispatcher, postFilterApplier) |
| `quote_link/` | `quoteLinkService`/`Repository`, `textQuoteResolver`/`Matcher`/`Repository` |
| `renderers/` | `boardRendererFactory`, `threadPageRenderer`, `threadRenderer`, `postRenderer`, `attachmentRenderer`, `commentFormatter`, `noscriptWidgetMenu`; `post/` (postCommentRenderer, postModuleHooks, postTemplateBinder, postWidget) |
| `request/` | `request` (`fromGlobals`, `getParameter`) |
| `routers/` | `modeHandler`, `routeTable`, `frontPageRouteTable`, `routeEntry`, `csrfRule`, `securityHeaders`, `routes/` |
| `template/` | `templateEngine` (`ParseBlock`), `pageRenderer` |
| `thread/` | `Thread`, `threadService`, `threadRepository`, `bumpLimitSweeper`, `postRedirect*`, `threadExtrasService` |
| `thumb/` | `thumbnailerFactory`, `gdThumbnailer`, `ffmpegThumbnailer`, `imageProbe`, `webpFrameExtractor` |
| loose files | `constants.php` (`GLOBAL_BOARD_UID`, `KOKO_VERSION`), `kokoLibrary.php` (logger, language), `overboard.php`, `userRole.php` (NONE 0, USER 10, JANITOR 25, MODERATOR 50, MANAGER 70, ADMIN 100, SYSTEM 200) |

## code/Puchiko/

`includes.php` requires the others **except `normalize.php`**, which must be required explicitly.
`array.php`, `misc.php` (small helpers); `background.php` (`BackgroundTaskInterface`, `Registry`,
`Dispatcher`) and `background-runner.php` (the detached process it spawns); `file.php`
(`writeFileAtomically`, `safeRmdir`, GPS stripping, video dimensions); `html.php` (`drawAlert`,
`truncateHtml`, DOM helpers); `json.php` (`sendJsonResponse`, `renderJsonErrorPage`,
`sendAjaxAndDetach`); `normalize.php` (filter normalization: NFKC, homoglyphs, diacritics);
`request.php` (`redirect`, `absoluteUrl`, header-injection sanitizing); `strings.php` (`sanitizeStr`,
`autoLink`, `truncateText`, `generateUid`, subdomain helpers).

## Request lifecycle (board page)

1. `boards/{id}/koko.php` requires `/koko.php`: `autoload.php`, `kernel::loadLibraries()`.
2. `kernel::bootWeb()`: `request::fromGlobals`, metrics/profiler, session, cookies, DB. Providers run
   in order: core, repository, boardList, site, then policy and frontContent.
3. `kernel::bootBoard()` runs `boardProvider`: the board from `./boardUID`, its config,
   templateEngine and moduleEngine.
4. `kernel::run()` wraps the handler: `BoardException` becomes a JSON error (ajax) or the error page
   with its code; any other Throwable is logged and served as a 500.
5. `modeHandler::forBoard()` (beforeRoute: `bumpLimitSweeper->tick()`), then `handle()`: gzip, read
   `mode`, `securityHeaders::send`, look up the `routeEntry` in `routeTable`, apply its `csrfRule`,
   call the route's `handle()`. Routes echo their output; there is no response object.
6. Board modes: '' `defaultRoute` (`?res=N` thread, `?page=N` live index, staff get page 1 live,
   others are redirected to the static index), `regist`, `status`, `admin`, `module`,
   `moduleloaded`, `account`, `boards`, `globalConfig`, `overboard`, `usrdel`, `rebuild`,
   `actionLog`, `managePosts`, `api`, and a few account and board actions.
7. Front page: `index.php` → `frontPage.php` → `bootWeb()`, `bootFrontPage()`,
   `modeHandler::forFrontPage()` with modes '' , `admin`, `logo`, `rebuildCache`, `editNews`, `editPage`.

## Posting pipeline (`routes/registRoute.php`)

Inside one `transactionManager->run()`: `postValidator->registValidate()` (referer, UA, POST),
gather input, thread sanity check, **`RegistGate`** (adminBan, antiFlood, readOnly, lockDown: refuse
before any upload is read), `handleFileUpload()` (`uploadPrecheck` size/type before exiftool or ffmpeg,
then validate files, plan thumbs), `validateAndCleanPostContent()` (spam check, **`RegistBegin`** where
antiSpam and the file bans run, length checks, cleanup), filters, metadata (time, password
hash, number), duplicate-file check, sage/age, **`RegistBeforeCommit`**, `postService->addPostToThread()`
(returns the uid), **`RegistPostInserted`**, attachments, action log, **`RegistAfterCommit`**, quote
links, prune. After commit: cookies, files written to disk, **`AttachmentsAfterInsert`**, webhook.
Then JSON for JS posters, or `handlePageRebuilding()` (new thread: full rebuild; reply:
`threadFragments::forgetThread()` then rebuild the affected pages) and a redirect.

## Render pipeline

- Thread page: `board::drawThread` → `boardRebuilder::drawThread`: fragment cache lookup (anonymous
  viewers only, keyed by variant and `stampFor`), `ViewedThread`, on a miss fetch posts,
  `PostsPrefetch`, `threadRenderer->renderThreadBlock`, store; then head + `MAIN` + footer.
- Index, static rebuild and overboard all go through `threadPageRenderer::renderThreads`, which reuses
  cached fragments and draws each thread with its own board's renderer from `boardRendererFactory`.
- `threadRenderer` → `postRenderer::render` → `post/postCommentRenderer` (`commentFormatter->commentToHtml()`
  plus quote links), `postTemplateBinder` (subject via `commentFormatter::fieldToHtml`),
  `postModuleHooks`, `attachmentRenderer`.
- `[[koko:...]]` markers: made by `commentMarker::make` at post time, expanded by
  `commentMarker::expand()` inside `PostComment` listeners (`module/dice`, `module/wordFilter`).

## Hooks

Each listener trait in `module_classes/traits/listeners/` is `{Hook}ListenerTrait` with
`listen{Hook}()`. Besides the posting hooks above:

- Page: `Head`, `ModuleHeader`, `PageTop`, `TopLinks`, `TopNavSection`, `SideNav`, `PostForm`,
  `PostFormFile`, `PostFormAdmin`, `FormFuncs`, `PostInfo`, `PostMenuList`,
  `Above/BelowThreadArea`, `Above/BelowThreadsGlobal`, `CommentBlock`, `CommentExtras`,
  `PlaceHolderIntercept`, `PageBottom`, `Foot`.
- Thread: `ThreadCssClass`, `ModuleThreadHeader`, `PostSeparate`, `ThreadDeletedPostCount`,
  `ThreadSeparate`, `ViewedThread`, `PostsPrefetch`.
- Post: `Post`, `PostComment`, `BelowComment`, `PostCssClass`, `OpeningPost`, `ThreadReply`,
  `ThreadPost`, `RenderTripcode`, `PostEditName`.
- Attachment: `Attachment`, `AttachmentCssClass`, `ImageUrl`, `FileUrl`.
- Widgets: `PostWidget`, `ThreadWidget`, `AttachmentWidget`.
- Staff: `StaffAlerts`, `Reports`, `StaffNavLinks`, `LinksAboveBar`, `MassModerateTools`,
  `ManagePostsHostPanel`, `ModuleAdminHeader`.
- `PostControlHooksTrait` registers admin-control and moderate-widget pairs.

Other traits: `BanCheckpointTrait` (`assertNotBanned`), `BackgroundTaskTrait`, `AuditableTrait`,
`IncludeHtmlTrait`/`IncludeScriptTrait`, `ToggleActionTrait`, `IndicatorTrait`.

Module base classes: `abstractModuleMain` (`getName`, `getVersion`, `initialize`, `ModulePage`),
`abstractModuleAdmin` (+ `getRequiredRole`), `abstractModuleFront` (`renderModulePage`,
`listenStaff`). Helpers on all of them: `getConfig`, `getModuleConfig`, `getModulePageURL`,
`includeStylesheet`, `includeScript`, `buildWidgetEntry`.

## DI container ids (`$container->get('id')`)

- core: `request`, `cookieService`, `globalConfig`, `databaseConnection`, `transactionManager`, `dbSettings`, `tableNames`
- repository: `accountRepository`, `accountService`, `loginAttemptRepository`, `actionLoggerRepository`, `actionLoggerService`, `banRepository`, `banAppealRepository`, `banService`, `fileRepository`, `fileService`, `threadRepository`, `threadService`, `postRepository`, `postService`, `deletedPostsRepository`, `deletedPostsService`, `postDeletionService`, `quoteLinkRepository`, `quoteLinkService`, `textQuoteResolver`, `postSearchRepository`, `postSearchService`, `postRedirectRepository`, `postRedirectService`, `capcodeRepository`, `capcodeService`
- boardList: `boardPostNumbers`, `boardPathService`, `boardRepository`, `configRepository`, `configService`, `boardService`, `boardRegistry`, `boardList`, `visibleBoards`
- site: `siteConfig`, `loginSessionHandler`, `authenticationHandler`, `loginAttemptService`, `IPValidator`
- policy: `staffAccountFromSession`, `currentUserId`, `postPolicy`, `postRenderingPolicy`, `accountPolicy`
- frontContent: `newsService`, `frontPageService`, `frontPagePolicy`, `frontPageCache`
- board: `board`, `config`, `templateEngine`, `moduleEngine`, `adminTemplateEngine`, `adminPageRenderer`, `softErrorHandler`, `adminLoginController`, `postValidator`, `postDateFormatter`, `overboard`, `boardApi`, `threadApi`
- frontPage: `frontPageRenderer`, `frontModuleEngine`, `frontPageLinks`, `frontAdminRenderer`, `frontLogoService`, `softErrorHandler`

## Modules

Files: `moduleMain.php`, `moduleAdmin.php` (staff page), `moduleFront.php` (front page part),
`config.php`, `{x}Repository.php`, `{x}Service.php`, `{x}Lib.php`, `{x}ActionType.php`,
`{x}Policy.php`, `{x}Task.php`, `templates/`, `migrations/`, `CLAUDE.md`. JS in
`static/js/module/{name}.js`, CSS in `static/css/module/{name}.css`. Starting points: `example`,
`blank`; idiomatic reference: `soudane`.

- Moderation: `adminBan` (ban tools, banned notice), `adminDel`, `deletedPosts` (view/restore),
  `fileBan` (hash), `perceptualBan` (perceptual hash), `hostNotes`, `notes`, `janitor`,
  `lockDown`, `lockThread`, `moveThread`, `sticky`, `autoSage`, `oldThread` (reply age limit),
  `readOnly`, `recentPosts`, `viewPosts`, `report`, `threadMod` (OP moderation), `staffAlerts`,
  `staffNav`, `rebuild`, `threadCache` (fragment cache stats)
- Anti-abuse: `antiFlood`, `antiSpam`, `csrfPrevent`, `fieldTraps` (honeypots), `proxyCheck`
  (Tor/VPN flags), `anonIp` (IP anonymization)
- Post text: `bbCode`, `emoji`, `emotes`, `dice`, `wordFilter`, `linkCleaner`, `tripcode`
  (tripcodes, capcodes), `nameRandomizer`, `addInfo`, `indexCommentTruncator`, `spoiler`, `edit`
  (post editing with revisions)
- Post display: `displayId`, `displayIp`, `countryFlags`, `imageMeta`, `animatedGif`,
  `soudane` (+1 votes), `youtubeEmbed`, `tegaki` (drawing)
- Pages and navigation: `catalog`, `search`, `threadList`, `sideNav`, `blotter`, `banner`, `ads`,
  `globalMessage`, `onlineCounter`, `postStats`, `cssHax` (per-thread CSS), `rawHtml`, `imageServer`
- Reader tools (mostly JS): `quickReply`, `threadWatcher`, `filter`, `segregator`, `privateMessage`
- API and debugging: `postApi`, `debugBar`, `excimerViewer`

## Utilities

`migrate-cli.php` (schema), `configEditor-cli.php` (board and global config), `post-text-format-cli.php`
and `post-text-restore-cli.php` (HTML to typed text and back), `vichanBoardImport-cli.php`,
`frontPageImport-cli.php`, `ban-import-cli.php`, `banner-import-cli.php`,
`migrateBlotterFlatfile-cli.php`, `migrateBoardConfigs-cli.php`, `migrateCountryFlags-cli.php`.
`genhash.php` is a small web form running `crypt()`, not a CLI script.

## static/js (non-module)

`koko.js` core globals (`kkStore` cross-subdomain storage, `$id`/`$class`, settings system);
`posting.js` ajax posting; `update.js`, `updateThread.js` thread auto-update; `qu.js` (quote
selection), `qu2.js` (OP quotelinks), `qu3.js` (hover previews, backlinks), `quoteLookup.js`;
`widgetMenu.js`, `postWidget.js`, `attachmentWidget.js`, `dropdownMenu.js`; `attachmentExpander.js`,
`gallery.js`, `inline.js`, `clipboard.js`; `massModerate.js`, `postDeletionLib.js`,
`checkboxDeletion.js`, `deletedStubs.js`, `threadToggle.js`, `admin.js`; `boardConfigForm.js`,
`frontEditor.js`, `backgroundTaskPoller.js`, `windowLibrary.js`, `style.js`; `flashembed.js` and
`ruffle/` for Flash.
