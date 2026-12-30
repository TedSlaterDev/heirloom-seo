=== Heirloom SEO ===
Contributors: orchardgrovemedia
Tags: seo, schema, sitemap, opengraph, indexnow
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 0.7.46
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
 
Lean, fast SEO essentials — titles, Open Graph, schema, sitemaps, IndexNow, llms.txt — with zero front-end bloat.

== Description ==

Heirloom SEO does the high-leverage SEO and social-sharing work, and nothing
else. No in-editor analysis scripts, no telemetry, no upsell nags, and **zero
CSS or JavaScript on the front end** — the only thing it adds to your pages is
the markup in the `<head>`. Built for PHP 8.1+ with no build step.

**Main features**

* Title and meta-description templates per content type (separate Posts and Pages), with per-post overrides
* Open Graph and Twitter (X) cards, with smart image fallbacks and per-network sizing (Facebook 1200×630, X 1600×900)
* Self-referencing canonical URLs on every page type, plus a filter so syndicated content can point to its source
* Robots controls (per-post and per-archive noindex, `max-image-preview`, …) and a virtual robots.txt, with an option to keep bots away from uploaded files
* A connected schema.org `@graph` — WebSite, Organization/Person (address, sameAs, optional LocalBusiness), WebPage, Article/NewsArticle, BreadcrumbList, optional WooCommerce Product, and a per-post JSON-LD escape hatch
* XML sitemap at `/sitemap.xml` (replaces core's; image entries, file-cached) plus a Google News sitemap at `/news-sitemap.xml`
* IndexNow submission to Bing, Yandex, Seznam, and Naver on publish and update
* A real `/llms.txt` for AI (curated, with hand-picked pages, served as a static file) and AI-crawler controls (block GPTBot, ClaudeBot, Google-Extended, …)
* One-click, non-destructive migration from Yoast, Rank Math, All in One SEO, and The SEO Framework — plus WP-CLI
* An SEO Health audit and JSON settings export/import — with breadcrumbs, attachment redirects, RSS attribution, and optional head cleanup
* Optional AI tools, with your own Claude or ChatGPT API key: drafts of missing excerpts, image alt text and category descriptions, plus suggestions for category merges and internal links. Off until you add a key, and nothing is saved until you've reviewed it

= Why Heirloom may outrun heavier SEO plugins =

The edge is speed and focus, not feature count — fast for visitors *and* editors:

* **Zero front-end CSS/JS.** Heirloom enqueues nothing on your pages, so it never touches render time or Core Web Vitals.
* **No editor bloat.** A classic PHP metabox instead of a heavy in-editor JavaScript analysis bundle.
* **Tiny database footprint.** One autoloaded option, per-post meta only when you customize a post, and no custom tables — proven on a 190,000-post site.
* **Cached, server-light output.** Sitemaps and schema are file-cached and chunked, so big sites never build giant responses on the fly.
* **You only pay for what you use.** Disabled features register no hooks; there are no telemetry calls, nags, or dashboard widgets.

Heirloom is narrower than the all-in-one suites by design — no content-analysis scoring, keyword tools, or redirect manager. It's faster because it does only the SEO essentials, which for most sites is the part that actually moves rankings and sharing.

= Support =

Questions, bug reports, and feature requests are welcome — email **ted@heirloomseo.com**, or open an issue on GitHub at https://github.com/TedSlaterDev/heirloom-seo/issues.

== Installation ==

1. Upload the `heirloom-seo` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** screen.
3. Visit **Heirloom SEO** in the admin menu to configure.

Theme authors can output breadcrumbs with `<?php heirloom_seo_breadcrumbs(); ?>`
or the `[heirloom_breadcrumbs]` shortcode. A post with Yoast's
`[wpseo_breadcrumb]` shortcode shows Heirloom's breadcrumbs once Yoast SEO is
deactivated. So does a theme still calling Yoast's `yoast_breadcrumb()`, where
Yoast's breadcrumbs were turned on (carried over from Yoast; Advanced tab,
"Theme's Yoast breadcrumbs").

== Frequently Asked Questions ==

= Does this work alongside Yoast or Rank Math? =

No — run only one SEO plugin at a time, or you'll get duplicate meta tags. A
notice will warn you if another is active.

= Where is the sitemap? =

At `/sitemap.xml`. It replaces the core WordPress sitemap. Yoast SEO's
sitemap URLs (`/sitemap_index.xml`, `/post-sitemap.xml` and the rest, which
Rank Math uses too) redirect to it, so an old robots.txt or Search Console
entry keeps working after a switch.

= Which engines get IndexNow pings? =

Bing, Yandex, Seznam, and Naver. Google does not use IndexNow; it discovers
changes via the sitemap and Search Console.

= I imported from Yoast before version 0.7.19. Are my noindex settings right? =

Possibly not. Versions up to 0.7.18 read Yoast's per-post "show in search
results" setting backwards. As long as Yoast's data is still in your database,
`wp heirloom-seo repair yoast-noindex` lists every post whose noindex setting
disagrees with what Yoast had, and changes nothing. Add `--fix` to correct
them after a confirmation, and `--exclude=<ids>` to skip posts you've changed
on purpose since the import.

= What do the AI tools do, and what do they cost? =

They write drafts of what your site is missing: excerpts, image alt text and
category descriptions. They can also suggest categories to merge and, if you
turn it on, links between your posts. They don't write articles or score your
SEO. Each draft waits on the Heirloom SEO → AI Tools screen until you save,
edit or skip it, and the Saved tab can undo a save.

You need an API key from Anthropic (Claude), OpenAI (ChatGPT) or both, and you
pay the provider directly. The Setup tab recommends a model for each job, shows
its price and estimates the cost of a run. Without a key, the tools do nothing.

= Where is my API key kept? =

In your site's database, apart from Heirloom's other settings, so a settings
export never contains it. The Setup screen shows only its last four characters.
To keep it out of the database, define `HEIRLOOM_SEO_ANTHROPIC_API_KEY` or
`HEIRLOOM_SEO_OPENAI_API_KEY` in wp-config.php instead. Deleting the plugin
always deletes a saved key.

== External services ==

**Claude, by Anthropic, and ChatGPT, by OpenAI.** Used only by the optional AI
tools, only with an API key you've added, and only when an administrator saves a
key, refreshes the model list or starts a job on the AI Tools screen. A job goes
to the provider whose model you picked for it, at api.anthropic.com or
api.openai.com. What is sent, besides your key and any notes for the writer you
typed in Setup:

* Excerpts: the post's title and text
* Image alt text: a copy of the picture, at most 1,024 pixels wide or high, with its file name, title, caption and the headline of its post
* Category descriptions: the category's name and its latest headlines
* Category merges: the names, post counts and parents of your categories
* Internal links: the post's title and text, and the headlines and dates of related posts

Posts that are password-protected, hidden from search engines or left out of
your AI exports are never sent. Anthropic's [terms](https://www.anthropic.com/legal/commercial-terms)
and [privacy policy](https://www.anthropic.com/legal/privacy); OpenAI's
[terms](https://openai.com/policies/services-agreement/) and
[privacy policy](https://openai.com/policies/privacy-policy/).

**IndexNow.** While IndexNow is on, the address of a post you publish or update
goes to api.indexnow.org with your site's IndexNow key, and from there to the
search engines that take part. See [indexnow.org](https://www.indexnow.org/).

== Changelog ==

= 0.7.46 =
* New: AI Tools, a screen under Heirloom SEO that works with your own Claude or ChatGPT API key. It drafts excerpts for posts without one, alt text for images without any, and descriptions for categories without one. You review each draft, change it if you like, and save or skip it. Nothing is saved before that, and the Saved tab can undo it. Without a key the tools do nothing.
* New: the same screen can read your list of categories and suggest which ones could be merged, with the reason. It only suggests; it never merges or deletes a category.
* New: internal links, off until you turn it on in Setup. For a post that links to none of your others, it finds related posts and suggests words already in the text to link. You choose which links to add.
* New: pick a model for each job, with a recommended one marked. Setup shows each model's price and an estimate for the job, and you can refresh the list when Anthropic or OpenAI releases a new model.
* New: "Pictures in posts", on the Advanced tab. Where a picture in a post has no alt text, your pages show the one from the Media Library. WordPress doesn't do that by itself: a picture already in a post keeps the alt text it had when it was added. Off by default.
* New: "Small categories", on the Robots tab. Set a number, and categories with fewer posts than that get a noindex and leave the sitemap until they have enough. Off by default.
* New: SEO Health warns when your site's other address (www, or without www) doesn't redirect to the real one, when the front page's title starts with "Home", and when the sitemap lists test pages, payment pages or almost empty pages.
* Fixed: for a post without an excerpt, the meta description could start with the label of a share or "follow us" button that another plugin adds to posts, or show the shortcode of a plugin you've removed. Descriptions now come from the post's own text. The same goes for the share text, the schema and llms.txt. Clear your page cache to update pages that are already cached.
* Fixed: an author's bio appeared in the schema with its HTML, such as link tags. It's plain text now.

= 0.7.45 =
* Fixed: the settings screen now says "Settings saved." after you save. Your changes were always saved, but nothing on the screen said so.

= 0.7.44 =
* New: "Keep bots away from images and other uploaded files", on the Robots tab. One box adds rules to robots.txt that shut out Google's image crawler and ask every other bot to stay out of your uploads folder, including bots that have rules of their own in the file. Facebook, X, LinkedIn, Slack and other link previews can still load your share images, and stylesheets and scripts in that folder stay open so Google sees your pages as visitors do. While the box is ticked, your sitemaps don't list images. Off by default, because it has a cost: Google can't show your pictures, or a site icon you uploaded, in Search, Images or Discover. To let one more bot in, add a group for it with `Allow: /wp-content/uploads/` under "robots.txt additions".

= 0.7.43 =
* Changed: a new look. The Settings and SEO Health screens and the admin menu show Heirloom's new logo, an heirloom tomato whose ribs are a pair of curly braces, like the ones around the schema data Heirloom writes for search engines. The screens' colors match it: deep green buttons, red accents, warm paper. Nothing changes on your site's pages, which still load no Heirloom CSS or JavaScript.

= 0.7.42 =
* New: the AI tab now shows a warning above the AI crawler boxes when a physical robots.txt file sits in your site root, because the web server sends that file and the boxes have no effect. Until now only the Robots tab warned about it, and the AI tab had one line of small print.
* Changed: the warning on both tabs now says to open /robots.txt right after removing such a file. Some servers answer "Not Found" for it instead of asking WordPress, and crawlers then see no rules at all.

= 0.7.41 =
* Fixed: /llms.txt showed the site name and tagline with HTML codes in them, such as "won&#039;t" for "won't" and "&amp;" for "&", because WordPress stores both that way. They are decoded now, in the file at the site root and at /llms.txt/. A summary typed into the llms.txt settings is decoded too. After the update the file is rewritten by itself, on the first visit to wp-admin or soon after by WP-Cron.
* Fixed: the schema.org JSON-LD had the same codes in the site name and tagline, and also in post titles ("&#8217;" for an apostrophe), category names, author names and breadcrumbs. Heirloom now decodes every string it writes there, once. A post's own custom JSON-LD is left exactly as written. "<" and ">" in the JSON-LD are now written as \u003C and \u003E, which every JSON reader treats the same. Clear your page cache to update pages that are already cached.

= 0.7.40 =
* Fixed: a post whose featured image was deleted from the Media Library, or whose featured image ID points at something that isn't an image (as imported posts can), printed no og:image at all, and the first picture in the content and the default share image weren't used either. Such an ID is now passed over, and the next image in line is shared. The same goes for a deleted Social image on a post, and for a deleted default share image, which now gives way to the site icon.
* Fixed: a post's Social image saved as "0" printed og:image as "http://0". It now counts as no Social image.

= 0.7.39 =
* Fixed: when a share image has no copy at the share size (1200×630), for example one uploaded before Heirloom was installed, og:image points at the full image but announced a smaller width and height: WordPress's numbers for fitting it into that size, such as 945×630 for a 1000×667 image. The image's real width and height are printed now. Images with a copy at the share size are unchanged.

= 0.7.38 =
* Fixed: a page with no featured image and no Social image shares the first picture in its content, but the share tags left out that picture's width and height. Without them, Facebook shows the first share of a new picture with no image while it processes it. That picture is now traced to its Media Library entry, and gets the share sizes, dimensions and alt text a featured image gets. One that isn't in the Media Library but is a file in uploads gets its size from the file; pictures on other sites are left as they were.

= 0.7.37 =
* Fixed: the sitemap listed taxonomies that have no pages for visitors, such as GenerateBlocks Pro's pattern collections. Their links redirect to the home page, and Search Console reports a redirect in a sitemap as an error. Only taxonomies with public archive pages are listed now, as in WordPress's own sitemaps. The index is rebuilt after the update, and the dropped sitemap answers "not found" at once.

= 0.7.36 =
* New: Yoast's breadcrumb settings carry over, under "Breadcrumbs" in "Carry over Yoast SEO settings" (Tools tab), with `wp heirloom-seo import yoast --settings-only --only=breadcrumbs`, and on first activation. The separator, home text, prefix ("You are here:"), the archive, search and 404 texts, "Show Blog page", "Bold the last page", and whether a post's trail shows its category: Yoast's default showed none, Heirloom's shows the primary category. Each has a new setting on the Advanced tab. An empty home text now leaves out the home link, as in Yoast, and the separator can be HTML, such as an icon.
* Changed: a theme's `yoast_breadcrumb()` call shows Heirloom's breadcrumbs only where Yoast's did: with Yoast's "Enable breadcrumbs for your theme" on (carried over), or a theme that declares Yoast breadcrumb support. Before, it printed a trail on sites that had Yoast's breadcrumbs turned off, where readers had never seen one. Advanced tab: "Theme's Yoast breadcrumbs". The `[wpseo_breadcrumb]` shortcode in posts still shows them, as under Yoast.

= 0.7.35 =
* Fixed: resuming a stopped import now keeps its "Overwrite existing Heirloom values" setting. After a new scan the box came back unticked, so resuming a run that was overwriting skipped every post after the stopping point and still said "Done". The Tools tab now shows the stopped run's setting and resumes with it. `wp heirloom-seo import` won't resume in the other mode: it says to repeat the flag, or to start over with `--restart`.
* Fixed: a theme that writes `echo yoast_breadcrumb( … )` showed the breadcrumbs twice. Like Yoast's, Heirloom's stand-in now returns nothing when it prints them.
* Fixed: carrying over Yoast's site identity for a person left out that person's profile links. Their website and the social profiles on their user profile (Facebook, X and the rest), which Yoast listed for search engines, now fill Heirloom's social profile URLs when that field is empty.
* Fixed: a category or tag's noindex set to "0" from WP-CLI or another plugin kept the archive out of the sitemap while its page said index, and "false" turned noindex on. Both now mean off.
* Fixed: SEO Health now warns when the News sitemap's category or tag has been renamed or deleted, instead of reporting "0 posts from the last 48 hours".

= 0.7.34 =
* New: imports from Yoast, Rank Math, All in One SEO and The SEO Framework can be resumed. If an import stops (a closed tab, a timeout, a server error), the next scan offers "Resume" from where it stopped, or "Start over". A batch the server fails is tried again three times before the import pauses. `wp heirloom-seo import` resumes on its own too: add `--restart` to start from the first post, or `--after=<post-id>` to start after a given post. Importing a very large site is also faster, since each batch now picks up where the last one ended instead of counting past every post before it.
* New: a front page meta description setting (Titles tab), for a front page that lists your latest posts or a static front page with no SEO description of its own. Variables work there. It used to be the site's tagline, with no way to change it.
* New: per-category and per-tag SEO description and "Hide from search engines (noindex)", on the category or tag's edit screen. A hidden archive also leaves the sitemap. The Yoast import brings over Yoast's description and noindex for each category and tag.
* New: Tools → "Carry over Yoast SEO settings" also covers Yoast's noindex for author, date and tag archives, its default share image and X username, its site identity for structured data (person or organization, name, logo, social profiles), and its front page description. As before, only settings still at Heirloom's defaults are listed, and you pick which groups to carry over. Activating Heirloom SEO for the first time on a site with Yoast's settings carries them over too.
* New: themes and posts still calling Yoast's breadcrumbs show Heirloom's instead once Yoast is gone: `yoast_breadcrumb()` and the `[wpseo_breadcrumb]` shortcode. A theme that called `yoast_breadcrumb()` without checking for it used to stop with an error. Turn this off with the `heirloom_seo_yoast_compat` filter.
* New: SEO Health warns about what makes sitemaps fail quietly: a cache folder WordPress can't write to, sitemap pages waiting to be rebuilt, and a Google News sitemap whose rule matches no category or tag (so it lists nothing).
* New: `wp heirloom-seo audit` exits with status 1 when a check reports an error, for use in scripts and monitoring. Add `--strict` to count warnings too, and `--format=json` for machine-readable output.

= 0.7.33 =
* Fixed: in the Classic editor, Preview Changes saved the Heirloom SEO box's unsaved values (SEO title, description, noindex and the rest) to the published post. Updating a post whose text had changed also cleared its primary category. Both came from WordPress saving a revision or preview copy with the same form data; the box now saves only with the post itself.
* Fixed: the emoji fix in 0.7.32 covered only saves from the post editor. A title or description written by WP-CLI, a scheduled task or another plugin, on a site whose database stores text as utf8mb3, still lost an emoji (and skipped Heirloom's cleaning of the text). Every write now goes through it.
* Fixed: on those sites, an emoji in a post's SEO description showed in its Heirloom box as a code such as "&#x1f680;" and went back that way on the next save. The box now shows the emoji.
* Fixed: with "Enable /news-sitemap.xml" unticked (Sitemaps tab), the sitemap index left the News sitemap out, but its address still served one. It now answers "not found". Ticking or unticking it refreshes only the News sitemap and the index, not every sitemap.
* Fixed: a post's own title or description imported from Rank Math printed Rank Math variables Heirloom doesn't share as written, such as "%sitedesc%" or "%currentyear%". They now come over as Heirloom's equivalents (Rank Math's %page% is Heirloom's %pagination%, its %sitedesc% Heirloom's %tagline%, and so on), the date variables print the date, and any other Rank Math variable is removed. To redo posts imported before, run the Rank Math import again with "Overwrite existing Heirloom values" ticked (`--overwrite` in WP-CLI); that also replaces titles and descriptions edited since.
* Improved: `wp heirloom-seo import` empties WordPress's in-memory cache after every batch, so importing a large site no longer runs out of memory partway through.

= 0.7.32 =
* Changed: the Yoast import no longer changes Heirloom SEO's settings. Before, one click meant for per-post data also replaced the title formats and separator, the RSS attribution setting and empty verification codes. Yoast's site settings now have their own box under Tools → "Carry over Yoast SEO settings". It lists what differs in three groups (site verification codes, the RSS attribution line, title formats and separator), shows each title format as it is now and as it would become, and carries over only the groups you tick. Verification codes start ticked, because they only fill empty fields and change nothing visitors see. As before, only settings still at Heirloom's defaults are listed, and a value you've edited stays. From WP-CLI: `wp heirloom-seo import yoast --settings-only`, with `--only=verification,feed,titles` and `--dry-run`. When Heirloom is first activated it still carries everything over, as before.
* New: SEO Health warns when Yoast SEO has a site verification code (Google, Bing, Pinterest or Baidu) that Heirloom SEO isn't printing, because a search console verified by its meta tag eventually drops the site's verified ownership.
* New: a primary category for posts in more than one category, as in Yoast SEO. Set it in the post's Heirloom SEO box (the field appears when the post has two or more categories). It is used for the breadcrumb trail, the %category% title variable and the article section in schema, and, when the permalink structure contains %category%, for the post's address. The Yoast import now carries Yoast's primary category over, so posts keep the breadcrumb and, on such sites, the address Yoast gave them; on a site already running Heirloom, run the Yoast import again (on a large site, `wp heirloom-seo import yoast` from WP-CLI). A post without one uses its first category, as before.
* Fixed: page 2 and later of a post split into pages (the Page Break block, or <!--nextpage-->) gave page 1's address as their canonical URL, which tells search engines to drop those pages. Each page now names its own address, as WordPress's own canonical tag does, and og:url follows.
* Fixed: with "noindex tag archives" or "noindex author archives" ticked (Robots tab), the sitemaps still listed those archives, so search engines were sent pages marked not to be indexed (Search Console reports them as "Submitted URL marked noindex"). They are now left out. Ticking or unticking either setting refreshes the sitemap index and those archives' sitemaps only.
* Fixed: on sites whose database stores text as utf8mb3 (common on older MySQL setups), saving an SEO title or description that held an emoji silently failed, and the old text stayed. Emoji are now stored the way WordPress stores them in post titles on such sites, and print as typed.
* Improved: updating Heirloom SEO no longer marks every sitemap out of date. Sitemaps written in an older format are still always rebuilt; otherwise only the sitemap index is rebuilt after an update, and on a large site the pages aren't all rebuilt in the following hours. `wp heirloom-seo sitemap regenerate` is no longer needed after an update.

= 0.7.31 =
* Fixed: adding one of Heirloom's internal routing parameters to any page's address made that page answer with a sitemap, llms.txt, the IndexNow key or a redirect to /sitemap.xml. On a host whose page cache ignores the query string, that answer could then be served to everyone who visited the page, for example a home page that redirected to the sitemap. These parameters now count only when Heirloom's own addresses (/sitemap.xml and the other sitemaps, /llms.txt, the IndexNow key file) set them. Sites using plain permalinks are unchanged.
* Fixed: %category% in a title format, or in a post's own SEO title or description, was saved as "tegory%", which then showed in titles. WordPress's text cleaner removes anything that looks like an encoded character, and "%ca" does. Title formats and a post's own title and description are now cleaned without that step. Formats carried over from Yoast were hit too, because Yoast's %%category%% and %%primary_category%% come over as %category%. If a title format on the Titles tab shows "tegory%", type %category% there again. A post's own title imported that way can be corrected in its Heirloom box, or by running the Yoast import again with `--overwrite`, which also replaces titles and descriptions edited since the import.
* Fixed: a title format left empty in Yoast's settings, where Yoast printed its built-in format, didn't come over, so Heirloom's different default stayed (posts kept "by" and the author's name, for example). Such a format now comes over as the one Yoast printed, and the warning about a different Tags format compares the formats Yoast printed. Run the Yoast import again to pick this up.
* Fixed: a post's own title or description imported from Yoast printed Yoast variables Heirloom doesn't have as written, such as "Best VPNs of %%currentyear%%". %%currentyear%%, %%currentmonth%%, %%currentday%% and %%currentdate%% now print the date as Yoast printed it, and any other Yoast variable is removed, as Yoast removed one it couldn't fill. An imported description holding variables, such as Yoast's %%excerpt%%, now has them filled in instead of printed. A separator left twice in a row by an empty variable now prints once.
* Hardened: the page title is escaped the way WordPress escapes its own, and title formats carried over from Yoast by WP-CLI or on first activation are cleaned as the Titles tab cleans them.

= 0.7.30 =
* Changed: a new look. Heirloom SEO has its own brand now, a red heirloom tomato with olive leaves, in place of the green leaf it shared with other Orchard Grove Media plugins. The Settings and SEO Health screens open with the Heirloom SEO logo, buttons, tabs and focus rings are olive with tomato accents, and the admin menu shows a small tomato. Only the admin screens changed: your site's pages still get no Heirloom CSS or JavaScript, and no setting or output changed.

= 0.7.29 =
* Fixed: switching from Yoast SEO changed every title on the site, because Heirloom's title formats differ from Yoast's: posts gained "by" and the author's name, category and tag archives lost "Archives", the separator became an en dash instead of Yoast's hyphen, and paginated pages lost "Page 2 of 5". When Heirloom is first activated, and when you run the Yoast import, Yoast's title formats and separator now replace Heirloom's wherever Heirloom's are still the defaults; one you have edited in Heirloom stays. On a site already running Heirloom, run the Yoast import again; `wp heirloom-seo import yoast --dry-run` first lists what would change. Heirloom has one format for every post type other than pages and one for every taxonomy, so those come from Yoast's Posts and Categories formats (the import warns when Yoast's Tags format was different). A Yoast format using a variable Heirloom doesn't have, such as %%currentyear%%, is left out and named by the import. Date archives keep WordPress's "Month: November 2026" where Yoast printed "November 2026".
* New: the %pagination% title variable prints "– Page 2 of 5" (with your separator) from page 2 on and nothing on page 1, as Yoast's %%page%% does. %page% still prints just the number. Posts' own Yoast titles imported from now on use %pagination% for %%page%%, and the import now also understands Yoast's %%name%%, %%searchphrase%%, %%term_title%%, %%archive_title%%, %%primary_category%% and %%pagenumber%%.

= 0.7.28 =
* Fixed: switching from Yoast SEO dropped the site verification codes entered in Yoast (Google Search Console, Bing, Pinterest, Baidu), so their meta tags disappeared from the home page, and a search console verified that way eventually drops the site's verified ownership when its periodic check finds no tag. When Heirloom is first activated, and when you run the Yoast import, Yoast's codes now fill Heirloom's empty verification fields (Social tab); a code already entered in Heirloom stays. On a site already running Heirloom, run the Yoast import again, or copy the codes over by hand. Heirloom has no setting for Yandex and Ahrefs codes; the import warns when Yoast has one, so you can verify the site with those services another way, such as a DNS record.
* New: the Yoast import says which settings it carried over, under the progress bar on the Tools tab and in `wp heirloom-seo import yoast` (`--dry-run` lists them without saving).

= 0.7.27 =
* Fixed: after a switch from Yoast SEO, its sitemap URLs answered 404, including /sitemap_index.xml, which the old robots.txt and Search Console point at. /sitemap_index.xml now redirects (301) to /sitemap.xml, and Yoast's sitemaps per type (post-sitemap.xml, page-sitemap.xml, category-sitemap.xml, post-sitemap2.xml …) to Heirloom's sitemap of the same type and page, or to /sitemap.xml when there is none. Rank Math uses the same names, so those work too. Like the sitemaps, the redirects are off while the XML sitemap is turned off and answer 404 while search engines are discouraged. They start working after the first admin page load following the update.
* Fixed: a site switching from Yoast SEO with Yoast's RSS "before" and "after" text both empty suddenly had "The post … appeared first on …" added to every feed item, and to email newsletters built from the feed, because Heirloom's RSS attribution is on by default. When Heirloom is first activated, and when you run the Yoast import, it now turns RSS attribution off if Yoast's RSS texts are both empty; otherwise the default stays. An RSS attribution setting already saved in Heirloom is never changed. On a site already running Heirloom, untick Advanced → RSS attribution, or run the Yoast import again.

= 0.7.26 =
* Changed: Heirloom now follows Settings → Reading → "Discourage search engines from indexing this site", as WordPress does with its own sitemaps. While it is ticked, the XML and Google News sitemaps and /llms.txt answer 404, robots.txt has no Sitemap line, nothing is sent to IndexNow, and the /llms.txt and IndexNow key files Heirloom wrote to the site root are removed. The sitemap cache stays up to date in the background, so unticking the setting brings everything back within a minute (caches keep those 404s for 60 seconds at most), both files included. A change made without saving the setting, such as a database copied to a staging site, a direct database edit or code that filters the option, is picked up on the next admin page load. Pages already say noindex in that state, as before.
* New: SEO Health shows "Search engine visibility" while search engines are discouraged: an error on a production site (where it would tell search engines to drop the site), a note on staging and development sites. The sitemap and IndexNow items say nothing is served or sent, and the sitemap and IndexNow key-file reachability checks are skipped in that state, since those URLs answer 404 on purpose.
* Fixed: on a staging copy made on the same server as the live site (files and database copied together), saving Heirloom's settings, turning IndexNow off, or deactivating or deleting Heirloom on the copy could delete the live site's IndexNow key file (and, on deletion, its /llms.txt), because the copied database pointed at the live site's files. Heirloom now only removes files at the site's own paths.
* Fixed: `wp heirloom-seo indexnow submit --post=<id>` was refused by WP-CLI ("Too many positional arguments") and never ran. It now also refuses while IndexNow is turned off.

= 0.7.25 =
* New: Sitemaps → "News posts" can be set to "Every post", for news sites where everything published is news. The Google News sitemap then lists every post from the last 48 hours, minus the excluded categories, tags and authors (use those to leave out sponsored or promoted posts), and every post gets NewsArticle schema; a post's own schema type in the Heirloom box still wins. The default stays "Posts in the News category or tag", and its category and tag choices are kept while "Every post" is on.

= 0.7.24 =
* Fixed: on hosts whose nginx page cache sets its own cache time (some managed hosts keep any URL like a sitemap for 3 hours, and nginx obeys that over the plugin's Cache-Control header), sitemaps were kept far longer than intended: new articles reached Google's view of the News sitemap up to 3 hours late, and one bad moment could leave an empty News sitemap in the cache for hours. Every sitemap response now also sends X-Accel-Expires with its own cache time (5 minutes for the News sitemap, 15 for the index, 1 hour for sitemap pages, 1 minute for a page that doesn't exist yet), replacing the host's value.
* New: leave chosen categories (with their subcategories), tags and authors out of the Google News sitemap, under Sitemaps → "Google News — leave out". Enter names or slugs separated by commas; entries that match nothing on the site are flagged under the field. The sitemap index stops listing the News sitemap when every recent news post is excluded.
* Changed: changing which posts count as news (the News category, tag or fallback name) or the new exclusions now refreshes only the News sitemap and the index, instead of every sitemap.

= 0.7.23 =
* Fixed: the Google News sitemap's 48-hour window was off by the site's time zone. WordPress read "48 hours ago" in the site's time zone but compared it with each post's UTC publish time, so a site on US Eastern time listed posts for about 52 hours, and a site east of UTC for less than 48 (about 39 hours in Japan). The window is now exactly 48 hours on every site. The sitemap index uses the same window when deciding whether to list the News sitemap.

= 0.7.22 =
* Improved: sitemap and llms.txt requests no longer run WordPress's main blog query first. That query counted every published post on every sitemap request, including requests answered from the cache.
* Improved: the Google News sitemap, and the index's check for recent news, now read only recent posts through an indexed date instead of every post in the News category.
* Improved: the sitemap index and the News sitemap get build slots of their own, so a burst of page builds never holds them up. A cached copy's one-day lifetime now varies by up to 10% per page, so pages built together don't all expire together.
* Changed: `wp heirloom-seo sitemap regenerate` now rebuilds every sitemap straight away, one at a time and the index last, instead of only clearing the cache. Crawlers keep getting the previous copies while it runs. It skips pages a visitor's request rebuilt meanwhile, changes nothing if a count query keeps failing, and lists any page it couldn't build or write. Run it after updating the plugin.
* Changed: clearing the sitemap cache (Tools → Flush, `wp heirloom-seo cache purge`, an update, or a change to a sitemap setting) now keeps each sitemap's previous copy for crawlers until the page is rebuilt, instead of answering them with 503s. A rebuilt page gets a new last-modified date only if its contents changed. Sitemaps written by an earlier version are always rebuilt rather than served as current.
* Fixed: a database error while a sitemap was being built could be cached as an empty or incomplete sitemap for up to a day. Now the previous copy (or a 503) is served and nothing is cached, and a retry doesn't reuse the empty answer WordPress kept from the failed query. Errors from another plugin's own queries (for example in a pre_get_posts hook) don't stop sitemaps being cached.
* Fixed: a page's last-modified date in the sitemap index now moves whenever the page's contents change, even when no post's modified date did (for example, a rebuild that picks up a change it missed), and the index is rebuilt to show it. Changes that rewrite every page (a new page size, the image or post-type settings, the permalink structure) mark every page changed. A database error can no longer wipe the stored dates.
* Fixed: changes made without saving a post now reach the sitemaps right away instead of after the one-day cache lifetime: the noindex flag or featured image set by a bulk tool, an importer or WP-CLI; deleting an image used as a featured image (only the pages of the posts that used it); permalink setting changes; renaming or deleting a category that appears in the permalink structure; changing a parent page's slug or parent, trashing or restoring it, or emptying it from the trash; deleting a user whose posts are reassigned; and, on multisite, changes made from another site of the network. `wp heirloom-seo repair yoast-noindex --fix` therefore no longer clears the whole sitemap cache.
* Changed: settings changes clear the sitemap cache only when a sitemap setting really changed, whether saved on the settings page or written by WP-CLI or code; saving the Sitemaps tab without changing anything no longer clears it. Hiding an author refreshes only the author sitemap.
* Fixed: Tools → "Regenerate IndexNow key" kept the old key.
* Fixed: a sitemap URL with an absurdly large page number could serve, and cache, a real page's contents. It now returns 404.
* Improved: bulk-editing many posts works out their sitemap pages in one pass over the index instead of one per post; terms are loaded only when the permalink structure or an include filter uses them; and building a post page no longer counts every post.
* Note: post sitemaps are paged straight from the database, so filters on WordPress's post queries (such as pre_get_posts) don't apply to them. To leave posts out, use the new `heirloom_seo_sitemap_include_post` filter; a post left out keeps its place, so the pages after it don't change. Removing or backdating an old post still moves every later post by one place, so the pages after it are rebuilt and re-advertised.

= 0.7.21 =
* Fixed sitemaps taking large sites down under crawler load. Every post save used to delete every cached sitemap file, so on a busy site the cache was almost always empty, and a crawler requesting hundreds of sitemap pages at once started hundreds of expensive builds in parallel until the server ran out of PHP workers. On a site with about 340,000 posts this produced repeated site-wide 504 errors, including in wp-admin.
* Changed: post sitemap pages now list posts oldest first, so a page keeps the same posts as the site grows. Publishing a post changes only the last page, and editing a post changes only the page it is on.
* Changed: saving, publishing, unpublishing or deleting a post now marks only the affected sitemap pages as out of date, instead of clearing the whole sitemap cache. llms.txt no longer clears the sitemap cache either.
* Changed: at most two sitemap pages are generated at the same time (filter `heirloom_seo_sitemap_build_slots`). Beyond that, a crawler gets the previous copy of the page, or a 503 with Retry-After when there is no previous copy, instead of an extra build.
* Improved: each sitemap page is now built from one indexed database query plus batched loading of its posts and featured images, instead of a sort over every post and a few queries per post.
* Improved: the sitemap index now shows a last-modified date for each page, so crawlers only need to fetch the pages that changed.
* Improved: sitemap responses now send a `Cache-Control` header (5 minutes for News, 15 for the index, 1 hour for other pages; filter `heirloom_seo_sitemap_max_age`) so a CDN can cache them. A cached copy is also rebuilt after a day even if no change was recorded (filter `heirloom_seo_sitemap_cache_ttl`), which catches changes made directly in the database.

= 0.7.20 =
* New WP-CLI command, `wp heirloom-seo repair yoast-noindex`, for sites imported from Yoast with version 0.7.18 or earlier (see 0.7.19). It compares each post's Yoast "show in search results" setting with its Heirloom noindex flag and lists the posts that disagree, without changing anything. With `--fix` (after a confirmation, or `--yes`) it adds or removes the flags to match Yoast, then clears the sitemap cache. `--only=add|remove`, `--exclude=<ids>` and `--format=table|csv|json|ids|count` narrow or export the list. It needs Yoast's post data to still be in the database, and it can't tell a flag the importer wrote from one an editor set later, so review the list first.

= 0.7.19 =
* Fixed the Yoast SEO importer reading Yoast's per-post "Allow search engines to show this post in search results?" setting backwards. Yoast stores 1 for "No" (noindex) and 2 for an explicit "Yes", and the importer had them swapped: posts an editor had explicitly set to appear in search results were imported as noindex, and posts set to noindex were imported as indexable. Posts left on Yoast's default were not affected, and the nofollow import was already correct. If you have already imported from Yoast, check posts where that setting was changed: running the import again adds the missing noindex flags, but it does not remove the wrong ones.

= 0.7.18 =
* Share-image lookups are now resolved once per request and cached, removing up to ~1 s of database time from uncached pages without a featured image on large sites. When the default share image (or a post's override) is stored as a URL, finding its media-library entry means an unindexed scan of the post-meta table; that used to run up to three times per page (og:image, twitter:image, schema) and now runs once, with the answer remembered in a transient. The cache refreshes itself whenever an image is uploaded, edited or deleted, and the share tags for media-library images are unchanged.

= 0.7.17 =
* IndexNow: the {key}.txt verification file is now written as a real file at the site root, not just served through a rewrite rule. Many servers (notably nginx) serve *.txt as static files and return 404 before WordPress ever runs, so on those hosts search engines could never verify the key and silently rejected every submission — with nothing in the logs to say why. The file is written on activation, on settings save, and on upgrade; rotating the key removes the old file; disabling IndexNow or deactivating the plugin cleans it up. A pre-existing file is never overwritten unless its contents already match the key (so a copy you created by hand is adopted rather than flagged), and an unwritable root now raises an admin notice instead of failing quietly. This mirrors how /llms.txt is already handled.

= 0.7.16 =
* Fixed a fatal TypeError on feed requests for a deleted or nonexistent author (e.g. /author/old-user/feed/): WordPress can hand back false instead of a user object there, which crashed the page context and returned a 500. Unexpected queried objects are now normalized to null, so those requests render an empty feed instead.

= 0.7.15 =
* Fixed a WordPress 6.7+ "translation loading triggered too early" notice (_load_textdomain_just_in_time, flagged by Query Monitor): the settings-page tab labels are now translated lazily at render time instead of when the plugin boots.

= 0.7.14 =
* "Hide this author from search engines" now hides the author more completely: hidden authors are removed from the article schema (the post is attributed to the site/organization instead), their byline and author-archive link are replaced with the site name across the front end and feeds, and they are dropped from the public REST API users endpoint (the classic author-enumeration vector) for anonymous requests. Editors still see real authors in the dashboard. Note: a hardcoded theme byline that doesn't use WordPress's standard author functions may need a small theme tweak.

= 0.7.13 =
* New "Heirloom SEO" section on the Edit User (author) screen with a "Hide this author from search engines" toggle — adds a noindex tag to the author's archive and removes them from the XML sitemap. Handy for keeping staff, bot, or aggregate author accounts out of search. Admins only.

= 0.7.12 =
* Breadcrumbs schema now always emits the required `item` URL for every breadcrumb — the final crumb falls back to the page's canonical URL, and any crumb without a resolvable link is dropped rather than output without `item`. Fixes Google Search Console "Missing field 'item' (in 'itemListElement')" errors that could occur when a category/term link couldn't be resolved.

= 0.7.11 =
* New leaf icon for the admin menu and the settings header (replacing the search and palm-tree icons) — a consistent brand mark now shared by the plugin, the website, and the social-share card.

= 0.7.10 =
* New ways to get help: a "Support & feedback" panel in the settings sidebar, a "Support" link on the Plugins screen, and a Support note in the readme — email the developer, or report a bug / request a feature on GitHub. Static links only; no tracking or phone-home.

= 0.7.9 =
* llms.txt polish: leads with a UTF-8 BOM so curly quotes and punctuation render correctly when a server sends the file as text/plain without a charset (nginx); titles now decode HTML entities (&#8216; → ‘); and Page/Post descriptions are built from the raw content — no "Read more", print-link, or other theme/plugin chrome — and trimmed to a concise length.

= 0.7.8 =
* llms.txt now serves at the standard /llms.txt (no trailing slash) on servers that hand .txt requests to static files (e.g. nginx) by writing a real file at the site root — the way Yoast does. It's regenerated when content changes and removed when you turn llms.txt off or delete the plugin. Falls back to the dynamic route (and shows a notice) when the site root isn't writable, already contains a non-Heirloom llms.txt, or on multisite. The file we manage is tracked so we never delete one you created.

= 0.7.7 =
* AI tab: llms.txt can now list a hand-picked set of Pages (About / Contact / Terms / Privacy / Shop named slots + additional pages) instead of all pages — posts stay automatic. Set Pages to "Only the pages I choose."
* Fixed /llms.txt 404ing on trailing-slash-permalink sites and behind CDNs: the rewrite now serves both /llms.txt and /llms.txt/ (also applied to /ai.txt and tdmrep). If a CDN cached the old 404, purge it.
* Removed the "Speculative signals" section (noai meta, TDM reservation, ai.txt) — research confirmed none are honored by any major AI crawler today; robots.txt remains the only respected control. The Signals module is gone.
* Default Posts title template is now %title% %sep% %sitename% %sep% by %author%.

= 0.7.6 =
* Titles & Meta: split the single "Posts & pages" title template into separate "Posts" and "Pages" fields. Your existing template migrates automatically into both.
* Fixed %author% not resolving on single posts/pages — it now uses the post's author (previously it only worked on author archives).

= 0.7.5 =
* Added an opt-in "Force document title" setting (Advanced tab, off by default) for themes that print their own &lt;title&gt; — e.g. a legacy wp_title() call in header.php — that the standard title filter can't override. When enabled, Heirloom buffers the page and collapses it to a single correct &lt;title&gt;.

= 0.7.4 =
* Settings → General: merged "Site represents" and "Organization type" into a single dropdown (A person / An organization / A local business). The address, phone, and price-range fields now appear only for a local business. Existing settings migrate automatically.
* Edit Post: the Heirloom SEO preview now shows the social/featured image, so it reflects the share card — not just the search snippet.
* "At a glance" box: added links to the Google News sitemap and /llms.txt (each shown when its feature is enabled).

= 0.7.3 =
* Google News: choose the news Category and/or Tag from dropdowns (stored as slugs, so settings export/import stays portable) instead of typing a term name. A post counts as news if it's in the chosen category or has the chosen tag — driving both the News sitemap and NewsArticle schema. Falls back to the named-"News" rule when neither is selected.

= 0.7.2 =
* Removed /llms-full.txt and the Markdown (.md) page versions — the heaviest, least-proven AI features. /llms.txt itself is unchanged.

= 0.7.1 =
* Fixed /llms.txt (and the other virtual endpoints) redirecting to a trailing slash — they now serve before WordPress's canonical redirect.
* Tightened the Edit Post panel: primary fields stay visible; advanced fields (canonical, schema type, robots, JSON-LD) collapse into an "Advanced" section.
* Added a PHPUnit + Brain Monkey unit-test suite (`composer test`) — runs without a WordPress install.

= 0.7.0 =
* Schema enrichment: Organization/Person identity now supports postal address, telephone, and sameAs social profiles; an optional LocalBusiness type with price range; opt-in WooCommerce Product schema (when WooCommerce is active); and a per-post "Custom JSON-LD" escape hatch merged into the page graph.

= 0.6.0 =
* SEO Health screen (no score, no gimmicks): conflicting plugin, robots.txt override, schema identity, sitemap & IndexNow reachability/validity, duplicate titles, and posts relying on auto-generated descriptions. Cheap config checks are instant; reachability + a content scan (≤5,000 posts) run on demand.
* WP-CLI: `wp heirloom-seo audit [--full]`.

= 0.5.1 =
* Settings export/import: download settings as JSON and load them on another site (Tools tab). Export omits site-specific secrets; import merges over current settings.

= 0.5.0 =
* Migration: one-click import of per-post SEO data (title, meta description, canonical, noindex/nofollow, social image, schema type) from Yoast, Rank Math, All in One SEO, and The SEO Framework. Non-destructive, idempotent, and batched for large sites — from the Tools tab or WP-CLI.
* WP-CLI: `wp heirloom-seo cache purge` · `sitemap regenerate` · `indexnow submit --post=<id>` · `import <source> [--overwrite] [--dry-run]`.

= 0.4.0 =
* AI controls tightened: per-post "Exclude from AI exports" field; one-click crawler presets (training / + AI search / all / allow all); preview links for llms.txt, llms-full.txt, and a sample .md; and a byte-size safety cap on llms-full.txt.

= 0.3.1 =
* Hardening from a code review. AI export endpoints (.md, llms.txt, llms-full.txt) now skip password-protected and noindex posts; per-post meta REST auth is object-specific (edit_post); llms-full.txt is capped (≤200 items, cached build).
* Settings saves now purge the sitemap/AI output cache; sitemap XML uses esc_xml(); the file cache is no longer .xml-suffixed.
* AI crawler controls are grouped by intent (training vs. AI-search vs. user-triggered) with visibility warnings; added the heirloom_seo/schema/graph filter.
* Media-library share images resolve back to attachment IDs so crops apply; attachment redirects allow offloaded/CDN media hosts; uninstall clears the version option; declared ext-dom/ext-mbstring; dropped non-polyfilled mb_strrpos.

= 0.3.0 =
* New AI tab: structured llms.txt + llms-full.txt, clean .md markdown versions of posts/pages, per-bot AI-crawler controls written to robots.txt, and opt-in noai / TDM-reservation / ai.txt signals.
* Moved llms.txt out of Advanced into the new AI tab.

= 0.2.3 =
* Redesigned the settings screen — branded header, tabbed cards, per-tab intros, and a quick-links sidebar.
* The Robots tab now warns when a physical robots.txt file exists (the server serves it directly, bypassing the plugin's additions).

= 0.2.2 =
* Sitemaps now ship an XSL stylesheet, so `/sitemap.xml` and the sub-sitemaps render as a readable table in the browser.
* Added `<lastmod>` to the sitemap index entries.
* Rewrite rules and the sitemap cache now refresh automatically on plugin update.

= 0.2.1 =
* Added `twitter:creator` (the author's X username, falling back to the site handle), plus an X (Twitter) username field on user profiles.
* Added `og:image:type` and `twitter:image:alt`.

= 0.2.0 =
* Per-network social images: og:image at the Facebook size (1200×630) and twitter:image at the X size (1600×900); reuses existing `facebook`/`twitter` image sizes if the theme defines them, otherwise registers its own, with a scoped crop-upscale for undersized originals.
* New `heirloom_seo/canonical` filter so other plugins can override the canonical URL (e.g. a cross-site importer crediting an original source).
* og:url and schema `@id`s now stay on this site even when the canonical points to another domain.

= 0.1.0 =
* Initial release.
