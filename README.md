# Multisite Tools

A toolkit of network admin utilities for WordPress multisite.

## Install

Copy this folder to `wp-content/plugins/multisite-tools/` and **Network Activate** it from Network Admin › Plugins.

## Settings

**Network Admin › Settings › Multisite Multitools** (also linked from the plugin's row on Network Admin › Plugins) has a tab for each module category (**Network administration**, **Content & publishing**, **Sharing & SEO**, **Blocks** and **Security & privacy**), each listing its modules with a checkbox to switch them on or off network-wide. Each tab saves only its own modules. Modules are on by default, including newly added ones, until they're switched off. The exceptions are Hide toolbar comments, Random taglines, Import from server and the hardening switches on the Security & privacy tab (Disable XML-RPC, Disable file editor, Hide WordPress version), which start off because they can change how sites behave.

The **Site colours** tab sets a colour for each active site, using the standard WordPress colour picker. The colour marks the site wherever the plugin lists sites: the Calendar, the Posts by Site widget, the Plugin and Theme usage columns, the Copy to site confirmation and, with the Toolbar site colours module, the admin toolbar. Sites without a custom colour get a default from a 10-colour palette based on their site ID, so a site has the same colour on every screen and for every user. **Default** in the picker clears a custom colour. Deleting a site removes its colour.

## Modules

### Plugin usage

Adds an **Active On** column to Network Admin › Plugins:

- **Network-wide**: network-activated.
- **N sites**: click to expand a list of the sites, each linking to that site's Plugins screen. Archived, spam and deactivated sites are labelled.
- **Not active on any site**: installed but unused, so a candidate for removal.

The plugin-to-site map is cached in a site transient. It's cleared whenever any site's `active_plugins` or `blogname` changes or a site is added, removed or updated, and it expires after 12 hours as a fallback.

### Theme usage

Adds an **Active On** column to Network Admin › Themes, listing the sites using each theme. A theme that's the parent of a child theme also shows **Parent theme on N sites**, since it can't be removed while those sites depend on it. Cached and invalidated the same way as Plugin usage, keyed on each site's `stylesheet` and `template` options.

### Site overview

Adds **Network Admin › Sites › Overview**: a table of every active site with its last published post and next scheduled post (with "3 days ago" / "in 2 days"), counts of published, scheduled and draft posts and comments awaiting moderation (each linking to the filtered screen on that site), and its theme. Sites are flagged when they:

- have **missed a scheduled post**,
- are **hidden from search engines** (Settings › Reading › Search engine visibility),
- have published nothing in **6 months**, or
- have **comments to moderate**.

A summary above the table counts each kind of problem, or says everything looks healthy. The figures are read fresh on each visit with two queries per 100 sites.

### Post type inventory

Adds **Network Admin › Sites › Post Types**, listing every custom post type on the network with the sites that register it and the sites that have content in it (with post counts). It also lists **orphaned content**: posts on a site whose post type isn't registered there, usually left behind by a removed or deactivated plugin or theme. Orphaned posts can't be seen or edited on their site, but they still take up space and turn up in exports and some queries. Each orphan is labelled:

- **Still registered on N other sites**: the plugin is probably just deactivated on this site. Reactivating it brings the content back, so that may be the better fix.
- **Not registered anywhere**: the plugin or theme is probably gone for good.

Post types are registered in code on each request, so Network Admin can't see another site's directly. Instead, each site records its registered post types in a `mst_post_types` option whenever they change, keeping admin and front-end requests separate because some plugins register post types in only one of them. A site that hasn't been visited since the module was switched on has no record yet. It's never reported as having orphans and is listed in a warning instead. **Refresh all sites** pings every active site's `wp-cron.php`, which loads that site's plugins and theme so it reports in, in the background; reload the page a minute later. Switching the module off and on again discards the old records, since post types may have been added in the meantime.

**Delete…** on an orphan opens a dry run showing how many posts, revisions, custom fields, comments, term assignments and attached media items are affected. Type the post type's name to confirm, and the posts are permanently deleted in batches of 50 with `wp_delete_post()`, along with their revisions, custom fields, comments and term assignments (term counts are updated). Attached media is kept and detached. The page re-checks that the type is still unregistered before every batch. There's no undo, so back up the site's database first. Only super admins (`manage_network`) can see the page or delete content. Archived, spam and deactivated sites aren't checked, since they can't report their post types.

### Media usage

Adds **Network Admin › Sites › Media Usage**: how much disk space each site's uploads take, and what's taking it. Click **Scan all sites** (or **Scan** on one site) to read the uploads folders. Sites are scanned one at a time, with progress shown, and the results are kept until the next scan, so the page loads instantly and shows when each site was last scanned.

Each file in a site's uploads folder is matched against its Media Library and counted as one of:

- **Originals**: files uploaded to the library. For a big image WordPress scaled down, this is the untouched upload.
- **Resized copies**: the thumbnails and other sizes WordPress makes from each image (and PDF), the `-scaled` version of big images, and backups kept by the image editor.
- **Not in library**: files no library item refers to, such as plugin caches and generated styles, files added by FTP, or leftovers from deleted items.

The network table lists every site, largest first, with its total size (with a bar split by those three groups), files, library items, the space taken by each group, its share of the site's storage quota (when **Site upload space** is limited under Network Settings) and when it was scanned. A summary above it adds up the network. Click a site for its breakdown by file type (images, video, audio, documents, archives, other) and by folder (each year, newest first, then folders made by plugins), its 25 largest library items (each with its copies, linking to its edit screen) and its 25 largest files not in the library. Library items whose original file is missing from the disk are counted and flagged, since they show as broken wherever they're used.

Sizes are read from the disk, since attachment metadata only records file sizes for uploads since WordPress 6.0 and says nothing of files outside the library. Links aren't followed, and the main site's scan skips `uploads/sites/`, where the other sites' files are, as WordPress's own quota does. Media offloaded to a cloud service (S3 and the like) isn't on the disk, so it isn't counted. A site with a very large number of files may take longer to scan than the web server allows for one request; if so the scan stops with a message. Results are kept in each site's `mst_media_usage` option.

### Network search

Adds **Network Admin › Dashboard › Search** (also in the toolbar under My Sites › Network Admin): search post and page titles across every active site, optionally including content, filtered by type and status. Results show the site (with its colour), type, status and date, newest first, with the match highlighted and **Edit** and **View**/**Preview** links. Up to 50 results per site are shown.

### Toolbar site colours

Shows each site's colour (from the **Site colours** tab) in the admin toolbar:

- a coloured bar down the left edge of every site in the **My Sites** menu, and
- a 3px strip along the bottom of the toolbar on the site you're on, in the admin and on the front end, so it's obvious which site you're editing. Network Admin has no strip, since it isn't a site.

### QueueBar

Adds a **N Scheduled** item to the admin toolbar on each site, for users who can edit posts, linking to that site's scheduled posts. It's hidden in Network Admin. It uses the same toolbar ID as the standalone QueueBar plugin, so having both active shows a single item.

It also adds a **Posts by Site** widget to Network Admin › Dashboard: a table of every active site (archived, spam and deactivated sites are left out) with its number of published, scheduled and draft posts, plus a totals row. Each count links to that site's filtered Posts screen. The counts are cached in a site transient that's cleared whenever a post changes status or is deleted on any site, a site's name changes, or a site is added, removed or updated, and it expires after an hour as a fallback.

### Hide toolbar comments

Removes the comments bubble, with its count of comments awaiting moderation, from the admin toolbar on every site. Comments are still under **Comments** in each site's admin menu. It starts **off**, since it changes the toolbar for everyone.

### Random taglines

Lets each site rotate its tagline. Under **Settings › Taglines** on each site, add alternate taglines, one per line. Each page view on the front end then shows one picked at random from the site's own tagline (set under Settings › General) and its alternates, wherever the theme shows the tagline: the header, the Site Tagline block, the browser title on the home page and so on. One tagline is picked per page view, so they all match on a page. A site with no alternates keeps its tagline as usual. It starts **off**, since it changes what visitors see.

The admin, REST API, cron, WP-CLI and the Customizer preview always see the real tagline, so editing it is unaffected. Page caching will show the same tagline until the cached page expires. The alternates are stored in each site's `mst_taglines` option.

### Default author

Lets each site choose an author who is automatically assigned to newly created posts, so an admin can write while posts are attributed to a lower-privileged account (keeping the admin username off the front end). Set it per site under **Settings › Default Post Author**; the list shows that site's users who can edit posts.

Only new posts of type `post` are affected. If the post is being created with the current user (or no one) as author, the default author is used instead; an explicitly chosen other author is respected. Nothing happens if the chosen user has since been removed from the site.

It uses the same `dpa_default_author` option as the standalone Default Post Author plugin, so existing settings carry over. Deactivate the standalone plugin once this is enabled, or each site will get two settings pages.

### Calendar

Adds **Dashboard › Calendar** in Network Admin and on every site, covering every site you can edit posts on (all active sites for super admins):

- **Month**: a calendar grid of published and scheduled posts, colour-coded by site, with a site filter and a legend. Scheduled posts have a dashed outline; missed ones a red edge. Click a post for a popup with its site, status, date and author, plus **Edit** and **View**/**Preview** links.
- **Agenda**: everything scheduled from now on, grouped by day ("Today", "Tomorrow", then dates), with any missed scheduled posts flagged at the top. Sites with an editorial schedule also get a list of **open slots**: due days in the next 14 days with nothing published or scheduled, each with a **Write a post** link.
- **Schedule**: each site's **editorial schedule**, the weekdays it should post on, as a grid of checkboxes per site. You can change a site's schedule if you can edit others' posts there (Editors and up), or are a super admin.

On the month grid, each day a site is due to post shows a dot in the site's colour beside the date: **filled** if the site has a post that day (published or scheduled), a **ring** if nothing is booked yet (click it to start a post on that site), or a **faded dashed ring** if the day has passed with nothing published. The legend lists each site's schedule, e.g. "Posts due Wednesdays and Sundays".

Each site with a schedule gets an **Editorial schedule** widget on its dashboard, headed with the reminder ("Posts due Wednesdays and Sundays") and listing its due days over the next two weeks with what's booked for each. Network Admin › Dashboard gets an **Editorial schedules** widget listing every site with a schedule and how many open slots it has in the next two weeks. Schedules are stored in each site's `mst_editorial_schedule` option. Due days are worked out in the time zone of the site you're viewing from.

Posts appear at their own site's local date and time, since sites can be in different time zones. Only the `post` post type is shown (see `MST_Calendar::POST_TYPES`), drafts aren't included, and each site contributes at most 500 posts per view. Posts are read with one indexed query per 100 sites, so the page stays quick on large networks.

### Copy to site

Adds a **Copy to site…** link to each post and page in the Posts and Pages lists. It opens a screen to choose the target site (any other active site you belong to, or any site for super admins), then creates a **draft** copy there with the same title, content, excerpt, categories and tags (created on the target if missing) and featured image (copied into the target's media library). You need to be able to create that kind of content on the target site.

With **Copy media in the content** ticked (the default), files from the source site's media library that the content shows or links to (images, PDFs and so on) are copied into the target's media library too, with their title, caption, description and alt text, and the content is updated to use them: file URLs, `wp-image-N` classes and the media IDs in image, gallery, cover, media & text, file, video and audio blocks. A resized image (`photo-300x200.jpg`) is traced back to its attachment and points to the target's file of the same size, or the full size if the target has no such size. A file is copied once however often the content uses it, and once if it's also the featured image. Files outside the media library, on other sites or that can't be read (e.g. offloaded to S3) are left pointing to the original site, and you're told how many. Untick the option to leave all media pointing to the original site. Custom fields and custom post types aren't copied. If the target site uses Default author, the copy gets that site's default author.

The copy remembers its original (in `_mst_copied_from` post meta) and the original its copies (`_mst_copies`):

- In the Posts and Pages lists, a copy is labelled **Copy from *site*** and an original **Copied to *site*** (or **Copied to N sites**).
- The Copy to site screen lists any existing copies, with **Edit the copy** links, and marks those sites in the list. Copying again still makes a separate copy.
- Deleting a copy removes it from its original's list.
- **Point search engines to this original** (off by default) makes the copy give the original as its canonical URL, so search engines treat the copy as a duplicate rather than competing with it. This applies only while the original is published and not password-protected, on an active site. It works with WordPress's own canonical tag, Yoast SEO and Rank Math. The copy's editor has a **Copied from** box linking to the original, where this can be changed later.

### Missed schedule fixer

Publishes scheduled posts that WordPress missed. WP-Cron only runs on a site when that site gets a visit, so a quiet site can sit on an overdue post until someone happens by.

- **Scan:** a visit to any site, at most every 5 minutes network-wide, checks every active site for posts more than a minute overdue (one UNION query per 100 sites) and pings each late site's `wp-cron.php` in the background, without slowing the visit.
- **Publish:** whenever a site's cron runs (pinged or natural), it publishes up to 20 of its own overdue posts. This also catches posts whose scheduled event was lost, which cron alone never publishes. Publishing on the site itself means plugins active only on that site (auto-posters, newsletters) still see the post go live.

- **Log:** each site keeps a log of the posts it published this way that were more than 5 minutes late or had lost their schedule (its last 20, for up to 90 days, in its `mst_missed_schedule_log` option). The **Missed schedules** widget on Network Admin › Dashboard lists the sites that missed most often in the last 30 days, each linking to its scheduled posts, and the 10 latest fixes, with each post's site, how late it was and when it was published, linking to the post. **Schedule lost** marks a post whose scheduled publish event was missing, which WordPress would never have published on its own. A site that keeps turning up is rarely visited or has cron trouble.

It still needs *some* traffic somewhere on the network, and the host must allow WordPress to make requests to its own sites (the same requirement as normal WP-Cron). Server cron is more reliable where available.

### Network digest

Adds a `[network_digest]` shortcode that shows recent posts from chosen sites as one feed, newest first, so one site can act as a digest of the others. Choose the source sites and how many posts to read from each (5 by default, up to 50) under **Network Admin › Settings › Network Digest**. Only published `post`s are shown, and archived, spam and deactivated sites are skipped.

Each item shows the featured image, title, a 30-word excerpt, the source site, author, date and tags, all linking back to the source site in a new tab. The first few posts are shown, with a **Load more** button that fetches more without reloading the page. Shortcode options:

- `per_page`: posts shown at first and per **Load more** click (default 3).
- `limit`: most posts shown in total, or 0 for no cap (default 60). Posts per source site also caps this.

For example: `[network_digest per_page="10" limit="30"]`.

Posts are read live from the source sites, not copied. The merged feed is cached in a site transient that's cleared when a post is published, edited, unpublished or deleted on any site, a site's name changes, a site is updated or removed, or the settings are saved, and it expires after 15 minutes as a fallback. The styles are in `assets/network-digest.css`, and every class starts with `network-digest`, so themes can override them.

It uses the same shortcode, settings and markup as the standalone Network Digest plugin, so existing pages and settings carry over. Deactivate the standalone plugin once this is enabled.

### Related posts

Shows posts that share tags or categories with the one being read, drawn from any sites on the network. Each site chooses its own sources under **Settings › Reading › Related posts**: tick any active sites (including itself), set how many posts to show (3 by default, up to 12), and choose whether they're added after each post automatically. Nothing is shown on a site until it picks at least one source.

With **Show after each post** unticked, place `[related_posts]` where you want the list instead, e.g. in a post or a single-post template. `title` sets the heading, or `title=""` for none. The shortcode also stops the automatic list on a post that uses it, so it never shows twice.

Terms are matched by exact slug, since each site has its own tags and categories: a post tagged `climate` on one site matches posts tagged `climate` on another, but not `climate-change`. Posts score 2 points per shared tag and 1 per shared category, and the highest-scoring are shown, newest first among equals. Scoring runs in the database, so the best matches are found however many posts share a term, with two queries per source site. Each site's default category ("Uncategorized") is ignored, and posts with no other tags or categories show nothing. Only published, non-password-protected `post`s are shown, and archived, spam and deactivated sites are skipped. Each item shows the featured image, title and date, plus the site name when it's from another site, and links to the post.

Each post's list is cached in its post meta (`_mst_related_posts`). A network-wide counter is bumped whenever a post is published, edited, unpublished or deleted on any site, a site's name changes, or a site is updated or removed, which makes every cached list rebuild on its next view. Changing a site's settings does the same for that site, and lists expire after 12 hours as a fallback. The styles are in `assets/related-posts.css`, and every class starts with `mst-related`, so themes can override them.

### Content stats

Three shortcodes for word and post counts, usable in any post, page or widget on any site:

| Shortcode | Shows |
| --- | --- |
| `[mst_word_count]` | Words in the current post. `id="123"` counts another post on the same site. |
| `[mst_word_count_total]` | Words in every published post on this site. |
| `[mst_post_count]` | Published posts on this site. `cat="news"` and `tag="travel"` (slugs, comma-separated) narrow it down. |

The two totals take `type="post,page"` to count other post types (default `post`), and `sites="all"` to count every active site in the network, or `sites="1,4"` for particular site IDs, e.g. `[mst_word_count_total sites="all"]` for words written across the whole network. Numbers are formatted for the site's language (e.g. `12,345`).

Words are counted the way a word processor counts them, so the numbers should be close to Word's or Google Docs'. HTML tags, block-editor markup (`<!-- wp:paragraph -->`), image and link URLs, scripts and shortcode tags are left out, though text inside a shortcode such as a `[caption]` counts. What's left is split on spaces, and every piece with a letter or number in it is a word: `don’t`, `café`, `2024`, `$50` and `well-known` are one word each, and a lone `—` or `&` is none. Each Chinese, Japanese or Korean character counts as a word. Only post content counts, not titles, excerpts or custom fields.

Word totals are cached per site and cleared whenever a post on that site changes, so a total is read from the database only after an edit; they're stored in each site's `mst_word_totals` transient. Post counts aren't cached, since they're a single query.

### Tag alignment

Adds **Network Admin › Sites › Tags**: a report comparing post tags across sites, to help bring them into line. Since Related posts matches tags across sites by exact slug, aligned tags give it more to match. Each tag lists the sites that have it, with its post count on each (linking to that site's Posts screen filtered by the tag) and an **Edit** link to that site's Edit Tag screen, where other changes are made by hand. Two changes can be made from the report itself: copying a tag to another site (see **One site only**) and merging variants (see **Merging tags**).

Choose which sites to compare (all active sites by default) and filter by tag name or slug. There are four tabs:

- **Shared**: tags whose slug is used on two or more of the chosen sites, most widespread first. **Names differ** flags a tag named differently on different sites (each site's name is shown beside it), and **Not on N sites** lists the chosen sites without it, each linking to a search of that site's tags for the name in case it has a variant.
- **Variants**: tags with different slugs that are probably the same tag, on one site or across sites, most used first. **Same words** means they match once lowercased, with hyphens, "and" and WordPress's `-2` suffix for duplicate slugs removed and each word made singular (`photos`, `photo-2` and `photo`; `e-mail` and `email`). A number that's part of the tag's name is kept, so `covid-19` doesn't match `covid`. **Similar spelling** means one letter apart, for tags of 8 or more letters with the same first letter (`photography` and `photograpy`). Tags that only contain one another, like `climate` and `climate-change`, aren't matched. **Merge…** merges a group (see **Merging tags**).
- **One site only**: tags only one of the chosen sites uses, most used first. **Copy to** creates the tag on another of the chosen sites, with the same name, slug and description but no posts. Nothing is copied if that site already has a tag with the same name or slug; you're linked to it instead.
- **Unused**: tags with no published posts, including tags used only on drafts or scheduled posts.

#### Merging tags

**Merge…** on a Variants group opens a confirmation screen listing each compared site's tags in the group, with their post counts. Choose the slug to keep (the most used is preselected) and click **Merge tags**. On each site:

- posts with any of the other tags get the kept tag instead (drafts and scheduled posts included), and the other tags are deleted, using WordPress's own `wp_delete_term()` with the kept tag as the replacement;
- a site that doesn't have the kept tag gets it by renaming its most used tag in the group to the kept slug and the name most posts use for it elsewhere, so its posts and description carry over.

Only the sites being compared are changed. Archive URLs for deleted slugs (`/tag/old-slug/`) stop working, and there's no undo. Related posts and Network digest caches are cleared afterwards.

Post counts are WordPress's own term counts, which count published posts. Tags are read fresh on each visit with one query per 100 sites, and each tab shows 100 rows per page. Archived, spam and deactivated sites aren't included.

### Social graph

Adds `og:image` and `twitter:image` meta tags (plus `twitter:card` set to `summary_large_image`) to single posts, pages and custom post types, so shared links on Threads, Facebook, X and others show a preview image. It uses the featured image, falling back to the site's **default sharing image** (set per site under **Settings › Reading › Social sharing**), then the site icon; if none exists, no tags are output.

It does nothing on sites running Yoast SEO, Rank Math, All in One SEO, SEOPress or The SEO Framework, which output these tags already. Use the `mst_social_graph_skip` filter to skip it in other cases.

### Design blocks

Adds blocks to the editor on every site, under the **Theme** category in the inserter. Each shows an image as a full-bleed background, under a coloured overlay, with text on top. The first two use the post's featured image:

- **Featured Excerpt**: the post's excerpt. Made for the top of a post or a single-post template. With no excerpt set, WordPress generates one from the content, shown greyed out in the editor until you write your own.
- **Featured Title**: the post's title as a heading (H2 by default). Made for blog index tiles: put it in the **Post Template** of a Query Loop, e.g. in the Home or Index template in the Site Editor. It links to the post by default.
- **Featured Link**: promotes a link within a post or page. Choose any image from the media library (**Add image** / **Replace image** in the toolbar), type the text over it (a heading, H2 by default, with bold and italic allowed), and set the link with the toolbar's link button, optionally opening in a new tab. Below the image is a description, made of paragraphs, headings, lists and buttons, each styled with its own block settings. See [Featured Link](#featured-link) below for how it differs.

In the toolbar, set the text's vertical position and alignment (and, for Featured Title, the heading level; on WordPress before 6.4 that's in the sidebar instead). In the sidebar, set the minimum height, the image focal point, the overlay colour and opacity, a text highlight colour, a tilt, and whether the whole block links to the post. **Tilt text** rotates the excerpt or title by an angle between ± the **Maximum tilt** (15° by default), for a scattered look across Query Loop tiles; each post gets its own angle from its ID, so it stays the same on every visit and matches between the editor and the front end. The text highlight puts a bar of colour behind each line of text (e.g. black bars behind white text) to keep it readable over busy images; it can be semi-transparent, and clearing it removes it. They also support wide/full width, text colour, typography (font family, size, weight, style, line height, letter spacing and letter case) and padding. Font families come from the theme: block themes and themes with a `theme.json` font palette offer them; other classic themes show no font family option. A title keeps the theme's heading styles except for the typography settings you change on the block.

Used on the post itself, the text can be typed straight into the block and is saved as the post's excerpt or title; in a Query Loop it's read-only. Without a featured image a block shows the overlay on a dark background, and with neither an image nor text it outputs nothing. Featured Excerpt also outputs nothing on a password-protected post.

#### Featured Link

Featured Link has every setting the other two have, with a few differences, since it isn't tied to a post:

- **Tilt text** is on by default and rotates the text by a fixed **Angle** (−45° to 45°, −5° by default) instead of a per-post angle.
- **Make the whole image a link** (on by default, once a link is set) makes the whole image clickable. With it off, only the text is a link, and it's underlined.
- Text colour, typography and padding style the image and its text, not the description.

The image and text are rendered on the server like the other blocks. The description is saved in the post content. With no image, text or description it outputs nothing; with only a description it shows just that. The image is decorative (empty alt text), so put the meaning in the text.

The blocks are rendered on the server, so they always show the post's current image and text. Switching the module off leaves the blocks in post content but they output nothing until it's switched back on. Blocks need WordPress 5.8 or later.

To add a block, create `includes/blocks/<name>/` with a `block.json`, `index.js` (plain JS using the `wp.*` globals, since there's no build step), `index.asset.php` listing its script dependencies and `render.php`, then add `<name>` to `MST_Blocks::BLOCKS`. Code shared between blocks lives in `includes/blocks/shared/`: the featured cover's editor script (`window.mstFeaturedCover`), stylesheet, `MST_Blocks::render_cover()` for a post's featured image, and `MST_Blocks::cover()` and `MST_Blocks::support_styles()` for a block that brings its own image or wraps the cover with more content.

### User audit

Adds **Network Admin › Users › Audit**: every user in the network with their role on each site (each linking to that site's Users screen in Network Admin, with Administrator roles highlighted and archived, spam and deactivated sites labelled), their last login and when they registered. Users are flagged as:

- **Super admin**,
- **Admin on N sites**: the Administrator role on at least one site,
- **No login in 90 days** / **Never logged in**, or
- **No sites**: no role on any site and not a super admin, usually left behind when a site was deleted or they were removed from one.

Tabs list each kind, with a search by username, name or email and 100 users per page. Admins who haven't logged in for 90 days are listed first and counted in a warning at the top, since unused accounts with admin rights are a common way in. It's a report only: change roles or remove users from the linked screens.

WordPress doesn't record logins, so from when the module is switched on it saves each login's time in the user's `mst_last_login` meta. Users with a live login session also have that session's start time, which fills in for those who logged in before. Until logins have been recorded for 90 days, a user without a recorded login isn't flagged as inactive, and the page says when recording started. Switching the module off and on again restarts that clock, since logins weren't recorded in between. Everything is read fresh on each visit, with one query for users, one per 500 sites for roles and one for logins.

### Import from server

For servers whose upload size limit is too small for large plugins, themes or media. Upload files to a folder on the server by FTP or SFTP, then bring them into WordPress from there. It starts **off**.

- **Network Admin › Plugins › Install from Server** and **Network Admin › Themes › Install from Server** list the folder's `.zip` files, each with an **Install** button. Tick **Replace the installed one** to update a plugin or theme that's already installed. Installing uses WordPress's own installer, so it asks for FTP details if the server needs them, and finishes with the usual **Network Activate** / **Network Enable** links. Only super admins can install.
- **Media › Import from Server** on each site lists the folder's files whose type the site allows. Tick the ones to add and click **Import selected files**. Each file is added with `media_handle_sideload()`, so the site's allowed file types and storage quota still apply, and thumbnails are made as for an upload; only the upload size limit is skipped.

Files are copied, not moved, so the same file can be imported on several sites. Tick **Delete … after importing** to remove each file from the folder once it's been imported (along with any subfolders it leaves empty). Subfolders are listed up to 5 levels deep, newest files first, up to 500 files. Hidden files are ignored.

Set the folder under **Network Admin › Settings › Server Imports**. It defaults to `wp-content/server-imports`, and is created if it doesn't exist. A folder outside the web root is safest, if your FTP account can reach one. When WordPress can write to the folder, it adds an `.htaccess` that stops Apache serving its files and an empty `index.php`; on nginx, add a rule denying access to it. WordPress's own folders (the WordPress folder or any folder containing it, `wp-content`, `plugins` and `themes`) are refused. Media imports are for super admins only, unless **Who can import media** is set to **Anyone who can upload files on the site**; the folder is shared by every site, so that lets authors on any site see and import everything in it.

### Hide usernames

Closes the common ways a logged-out visitor can find login names:

- `?author=N` returns a 404 instead of redirecting to `/author/<username>/`.
- The REST API `/wp/v2/users` endpoints return 401.
- The `users` sitemap (`wp-sitemap-users-1.xml`) is removed.
- `author-<username>` body classes and `comment-author-<username>` comment classes are dropped (the ID-based `author-N` class stays).
- Failed logins say the username, email or password is incorrect, without saying which.

Logged-in users are unaffected, so the editor's author picker keeps working. Author archive URLs (`/author/<slug>/`) still use each user's nicename, which defaults to their username. There's no screen for changing it, but WP-CLI can: `wp user update <id> --user_nicename=<new-slug>`.

### Hardening switches

Three small protections on the Security & privacy tab. They start **off**; switch on the ones you want.

- **Disable XML-RPC**: `xmlrpc.php` returns 403, and the `X-Pingback` header and RSD link are removed. Bots use XML-RPC to guess passwords and send pingback spam. Don't switch this on if you use Jetpack or an app that publishes over XML-RPC.
- **Disable file editor**: removes the theme and plugin file editors everywhere, the same as `DISALLOW_FILE_EDIT`, so a stolen admin login can't edit code.
- **Hide WordPress version**: removes the generator tag from pages and feeds, and on the front end replaces `?ver=<WordPress version>` on core scripts and styles with a hash of it, so caches still refresh after updates.

## Adding a module

1. Create `includes/modules/class-mst-<slug>.php` with a class that has a `register()` method and static `label()`, `description()` and `category()` methods. `category()` returns one of the keys in `MST_Settings::categories()` (add a new category there if none fits). Optionally add an `enable()` method to reset any state when the module is switched back on, and a static `default_enabled()` returning `false` for a module that should start off.
2. Add `'<slug>' => '<Class_Name>'` to `Multisite_Tools::MODULES` in `includes/class-multisite-tools.php`.
