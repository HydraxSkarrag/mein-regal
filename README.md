# Mein Regal

A self-hosted bookshelf: scan a barcode, fetch the book's details, catalogue it.
Runs on ordinary PHP web space with no shell access.

It exists because [bookstats.de](https://bookstats.de) shut down, and a collection
of 3,042 books grown over years would otherwise have survived only as a CSV file.

Written for the bookshelf of [Bücherhausen](https://www.buecherhausen.de/) and
passed on from there. Every installation shows a line in its footer saying so,
linking to the project and to that blog — please leave it there. It is a
request rather than a condition: the licence asks nothing of what a running
installation puts on the screen.

<p>
  <img src="docs/screenshots/regal.png" alt="The shelf: a grid of book covers, filters for series, genre and author down the left, search and the reading-status chips across the top." width="880">
</p>

## What it does

- **Scan barcodes** in the browser, on a phone or a desktop. Uses the browser's
  own detector where there is one and falls back to a bundled library.
- **Fetch book data** from the German National Library, Google Books and Open
  Library, in whichever order the ISBN suggests. Two switches hold for a whole
  run: shelve as read, and leave out the catalogue's genres and labels - for a
  shelf whose vocabulary is its own.
- **Covers** from the free sources, or photographed yourself.
- **The shelf** with search, filters and sorting; public to read, editing behind
  the login.
- **Genres and labels.** An import brings hundreds of "genres" that are not
  genres - a binding, an age range, a shop category. Each one is filed as a
  genre or as a label by hand, and the ones that are really a field of the book
  are folded into that field. Removing one hides it and keeps its links, so it
  can be restored; removals and merges survive the next import. A whole shelf
  can also be given its genres and labels from a file in the full export's
  format, with a preview of every book before anything is written - and the
  export taken just before is the way back.
- **Statistics** in public — `'public_stats' => false` keeps them to yourself —
  with a page for every year of reading, its months and its books,
  and a **dashboard** with data quality and a to-do list in private.
- **Review links.** Point it at a WordPress blog and it matches the blog's posts
  against the shelf - on the ISBN in the post first, on title and author second -
  and links each book to the review of it. Undecided matches are listed rather
  than guessed at.
- **Import** from [Bookstats](https://bookstats.de) (the CSV export) and from
  Reado (the data export, ZIP or JSON). The file is recognised by itself, a dry
  run reports first, and books already on the shelf are completed rather than
  added twice.
- **Export** in three formats and a nightly **backup** of database, catalogue and
  covers, downloadable from the data page so a copy can leave the server.
- Interface in German and English — `'language_switcher' => false` drops the
  switch for a shelf that is only read in one — and about, imprint and privacy
  policy are written in the browser, one text per language.

## What it looks like

Shown with the shipped defaults — no logo, no theme of anybody's. An
installation with its own [logo and colours](#4-your-own-logo-and-colours) looks
different from the first page on.

| | |
|---|---|
| [![One book](docs/screenshots/buch.png)](docs/screenshots/buch.png)<br>**One book.** Everything from the catalogue, the series it belongs to and the volume after it — one click away. | [![One series](docs/screenshots/reihe.png)](docs/screenshots/reihe.png)<br>**One series**, in volume order. A volume published in two parts sits at 9 and 9,5, and where a total is recorded the page names the volumes that are missing. |
| [![Adding a book](docs/screenshots/erfassen.png)](docs/screenshots/erfassen.png)<br>**Adding a book:** the camera, or the digits typed in, or a search by title. | [![Statistics](docs/screenshots/statistik.png)](docs/screenshots/statistik.png)<br>**Statistics**, drawn server-side in CSS and SVG. No chart library, and nothing fetched from anywhere. |

<p>
  <img src="docs/screenshots/mobil.png" alt="The shelf on a phone: two columns of covers, and a bottom bar with the shelf, the pile, the round scan button and the statistics." width="300" align="right">
</p>

**On a phone**, which is where a shelf is actually filled: the filters fold into
a drawer, and the scan button is the round one in the middle of the bar. That is
the one action that matters standing in front of a bookcase.

<br clear="all">

## Requirements

PHP 8.1 or newer with `pdo_mysql`, `gd`, `mbstring`, `curl` and `simplexml`;
`zip` as well for the backup of the covers and for reading a Reado export as it arrives.
MySQL or MariaDB. HTTPS is not optional — no browser grants camera access over an
unencrypted connection.

Tested on all-inkl Privat+ (PHP 8.3, no SSH), which is also what CI runs. `intl`
is used when present but is not required.

## Setting it up

### 1. Upload the files

The application code belongs **above** the document root, not inside it:

```
regal/
  app/  bin/  migrations/  schema.sql
  config.php          <- credentials, on the server only
  storage/            <- logs and backups
  public/             <- the document root points here
```

With all-inkl, set the subdomain's document root to `regal/public/` under
*Domain → Subdomain*. **If it points at `regal/` instead, the entire source is
readable over HTTP.** That is the one setting that has to be right.

### 2. Create the database

Load `schema.sql` once through phpMyAdmin. That is the whole of it — a new
installation needs nothing else, and there is no migration to catch up on.

`migrations/` holds a dated `.sql` file per schema change made *after* a
release, applied the same way, by hand. They are not run automatically: there
is no runner, because there is no shell here to call one.

### 3. Configure

Copy `config.sample.php` to `config.php` and fill it in: credentials, site name,
the contact details for the imprint and privacy policy, `cron_secret`. The file
belongs next to `app/`, never inside `public/`, and never in the repository.

Leaving `blog_url` and `blog_name` empty is fine — the link to a blog then simply
does not appear. A shelf does not have to belong to one.

Five settings decide what the installation is rather than how it looks:

| Setting | Default | What it does |
|---|---|---|
| `default_sort` | `recent` | the order the shelf opens in: `recent`, `read`, `acquired`, `title`, `year`, `rating` or `series`. Visitors can still pick another |
| `public_stats` | `true` | statistics for visitors; `false` puts them behind the login and drops them from the sitemap |
| `language_switcher` | `true` | the choice of German or English; `false` serves `locale` and nothing else |
| `review_blog_url` | empty | the WordPress blog `bin/reviews.php` matches against. Empty means nothing is ever contacted |
| `ai_crawlers` | `false` | whether crawlers collecting training text are welcome. `false` writes a `Disallow` for each into `robots.txt`; search engines are unaffected |

**The picture a shared link carries** - on Facebook, WhatsApp, Signal and the
rest - is drawn for each installation from what it already says about itself:
the name, the blog, the theme's colours and the logo, with three covers on a
shelf. `share_books` in `config.php` names those books, by ISBN or by the
address of their page; without it they are the three newest. It is drawn once,
kept under `public/covers/share/` and drawn again only when something on it
changes - the file name changes with it, which is what makes the platforms
fetch it anew. A book page shares its own cover instead. Drawing needs GD with
FreeType; without it pages simply carry no picture.

### 4. Your own logo and colours

The shelf ships with a neutral mark and a neutral palette so a fresh
installation looks finished rather than borrowed. Both are replaceable, and
both are replaced in the same place.

**Colours, shapes and typefaces** are tokens on `:root` in `public/css/style.css`,
and nothing in that file uses a colour that is not one. A theme is therefore
one small file that restates some of those tokens. Three layers, in this order:

| | |
|---|---|
| `public/css/style.css` | the neutral default, always loaded |
| `public/css/themes/<name>.css` | a shipped theme, chosen with `'theme' => '<name>'` |
| `public/assets/brand/theme.css` | yours, loaded last, wins |

Shipped so far: **`buecherhausen`** (red on near-white — the look this was first
drawn in) and **`night`** (the default, but dark when the reader's system is).
Copy either as a starting point.

One place ignores that order on purpose: paper. `style.css` ends in an
`@media print` block that restates the palette as ink on white, and it puts it
on `html:root` rather than `:root` so that it outranks the two layers loaded
after it. A theme has no reason to have thought about printing, and a dark one
that had not would print pale text onto a ground the printer leaves white. A
theme that does want a say on paper takes it back with an `@media print` of its
own.

The third layer is the private one. It sits beside the logo, is excluded from
Git and from the deployment, and is the right place for an installation whose
appearance is nobody else's business. Web fonts of your own go next to it in
`public/assets/brand/fonts/` and are referenced from `theme.css` with a
relative path — never from a font service, which would hand every visitor's
address to a third party and cost the site its consent-banner-free standing.

A `<meta name="theme-color">` and the web app manifest are not CSS and cannot
read a custom property - which is usually where a second copy of the colour
ends up in a configuration file, and then drifts. They are read out of the
theme's own `--bg` instead, and a theme that wants the browser chrome in some
other colour says so with `--meta-theme-colour`. A theme defining both schemes
gets both tags, so the address bar follows the page rather than sitting next
to the wrong one half the time.

**Logo and icons** go in `public/assets/brand/`:

| File | Used for |
|---|---|
| `logo.svg` or `logo.png` | the header, scaled to 36 pixels tall |
| `favicon-32x32.png` | the browser tab |
| `favicon-192x192.png` | the home-screen tile |
| `apple-touch-icon.png` | the same on iOS, 180×180 |
| `og.jpg` or `og.png` | the picture a shared link carries, instead of the drawn one; 1200×630 is what the platforms ask for |

Whatever is there wins; the rest stays on the default. The folder is excluded
from Git **and** from the deployment, so your logo is neither published with the
source nor overwritten the next time you deploy — the same treatment
`public/covers/` gets, and for the same reason. Until something is in it, the
setup page and the dashboard say so.

`public/assets/logo.svg` is the source the default PNG icons were drawn from;
copy it if you want a starting point in your own colours.

### 5. Create an account

Open `https://your-address/setup` and create the first account. The page answers
only while no account exists; afterwards it is a 404 like any unknown address.

Creating the account also writes a German imprint and privacy policy into the
database, carrying the name and address of the account just created. What it
cannot know — your postal address, who hosts the site — is marked in the text
with a ⚠ rather than left blank, because an empty line in an imprint reads
like a formatting slip and survives for years.

**Read both before going live**, and fill in the marked places under
`/imprint` and `/privacy`. They describe an installation with no analytics,
no CDN and no embedded images, because that is what this application is — but
the details are yours, and the text is not legal advice.

With shell access:

```bash
php bin/setup.php --email=you@example.org --name="Your Name"
```

Without `--password` one is generated and printed once. After that only its hash
is stored.

### When it does not start

A page reading "Die Anwendung konnte nicht gestartet werden." means PHP ran
and the application did not. It names the kind of failure, and writes the
whole of it - message, file, line and underlying cause - to `boot-error.log`
beside `config.php`, above the document root. Fetch that with the same FTP
client that put `config.php` there.

The same file takes what went wrong while the site kept running: a book that
could not be saved, an import that broke off, a nightly backup that failed.

It writes its own file because `error_log()` cannot be relied on: on some
hosts, all-inkl among them, PHP logs nowhere at all until `error_log` is
given a path in `.user.ini`. There is a commented line there for it.

### 6. Import an existing collection

Two formats are read, and which one it is gets recognised from the file:

| From | File | Brings |
|---|---|---|
| **Bookstats** | the CSV export | title, people, ISBN, year, genre, pages, binding, price, status, rating, dates, how it was acquired, notes |
| **Reado** | the data export, as the ZIP it arrives in or the JSON inside | title, people, ISBN, publisher, pages, binding, language, price, status, rating, dates, series and volume |

Upload it under *Admin → Data*. First **without** the "really write" box —
that produces only the report naming duplicates, missing ISBNs and ambiguous
author fields. Then with it.

A shelf that already has books is fine. Those that are in the file are found by
ISBN, or by title and author where one side has no ISBN, and only their blank
fields are filled. Where shelf and file disagree about a reading status or a
rating, the report says so and the shelf keeps what it has.

What Reado does not export is missing afterwards: covers and the year of
publication, which the nightly lookup finds by ISBN, and genres, of which the
file only holds internal codes. A finish date that is really the day a whole
collection was moved into Reado is left out; the real ones come from its reading
journal. Books marked as not owned are skipped. The file also holds the account
it came from - address, device tokens, comments - and none of that is read.

Three thousand books are roughly 23,000 database statements, so five to twenty
seconds depending on the server. It runs in one transaction: if it fails, nothing
half-imported is left behind.

With shell access:

```bash
php bin/import.php --file=books.csv            # dry run, writes nothing
php bin/import.php --file=books.csv --commit
php bin/import.php --file=reado.zip            # the same for Reado
```

### 7. Set up the cron jobs

all-inkl's scheduler calls a URL rather than running a script. Under
*Tools → Cronjobs*. There are two jobs, and they do not want the same rhythm:

| | Address | How often |
|---|---|---|
| **Backup** | `https://regal.example.org/cron/backup?key=SECRET` | every night |
| **Lookups** | `https://regal.example.org/cron/enrich?key=SECRET` | see below |

Or, if you would rather have one entry than two:

```
https://regal.example.org/cron?key=SECRET
```

which does both, the copy first — so a night that runs out of time has at least
left a backup. That guarantee is the one thing you give up by splitting them:
with two entries the order is whatever you scheduled.

The backup lands in `storage/backup/` on the same server, which is no help when
the server is the problem. **Admin → Data → Backups on the server** lists every
copy and hands it out behind the sign-in; download one now and then and keep it
elsewhere. A copy that could not be written completely is reported as `FAILED`,
with status 500, and the older ones are kept until a whole one has replaced
them. The database dump and the cover archive are the two things no export
contains.

Expired sign-in tokens are cleared out at the end of whichever job ran. It takes
milliseconds and has no address of its own, because nobody would ever want it on
a rhythm of its own.

**How often to run the lookups.** It depends on how full the shelf is, and there
are really two phases:

- **While it is filling up** — after importing a collection, most books arrive
  without covers and with holes in their details. Run it **nightly**. It works
  through a few hundred a night; going from half-covered to nearly complete took
  a few weeks on a shelf of three thousand.
- **Once it is full** — new books get their data when they are scanned, so this
  job only catches what the sources did not have at the time and may have since.
  **Weekly is plenty**, and monthly is defensible.

You can tell which phase you are in without guessing: **Statistics → Still
missing** counts the books without a cover, an ISBN or a genre, and the run log
says `looked up 0` on a night when there was nothing left to ask about.

Times: the small hours, and the backup before the lookups if you run both — say
03:00 and 04:00. Nothing here is urgent, and the data sources are somebody
else's servers.

**The lookups run against a time budget** rather than a number of books: 120
seconds by default, after which they stop and continue next time. They wait
between requests on purpose, so as not to lean on the free sources — for three
thousand books that would be hours, which no cron job survives. Adjust with
`&budget=180` (clamped to between 20 and 240 seconds).

**Every run is logged.** The lines are appended to `storage/cron.log` and shown
under *Admin → Data*, newest first, with failed steps picked out; the file
keeps the last forty runs. Without it a run existed only as the answer to the
call: fine for "did it work last night", useless for "since when has it been
finding nothing". If your control panel offers a notification address, put yours
in as well — then you get the same lines by mail.

A mistyped address is a 404, which the cron service reports as a failure. That is
deliberate: the alternative was naming the job in a parameter, where a typo would
have left the endpoint guessing what was meant and answering 200 either way.

## Tools

```bash
php bin/export.php --format=bookstats     # the original format, reads back in
php bin/export.php --format=full          # every column, UTF-8
php bin/export.php --format=json          # the same fields as full, as lists
php bin/backup.php --keep=30              # database, catalogue and covers
php bin/enrich.php --limit=100            # fill in missing covers and details
php bin/covers.php                        # what the covers look like, and why some are missing
php bin/covers.php --refresh              # fetch the sources' larger renditions
php bin/covers.php --prune                # cover files nothing points at any more
php bin/reviews.php --fetch               # match the blog's posts against the shelf
php bin/tags.php                          # take catalogue numbers out of tag names
php bin/check.php                         # are the data sources reachable?
php tests/run.php                         # the tests
```

The tests run against SQLite unless told otherwise. Against a MySQL or MariaDB
server - which is what production runs on, and what the CI checks every push
against - they take a user allowed to create and drop databases:

```
REGAL_TEST_MYSQL_HOST=127.0.0.1 REGAL_TEST_MYSQL_USER=root REGAL_TEST_MYSQL_PASS=secret php tests/run.php
```

Each test gets a database of its own, `regal_test_<pid>_<n>`, dropped again at
the end of the run.

`bin/covers.php`, `bin/reviews.php` and `bin/tags.php` write nothing until
`--commit`, and say first what they would do and to which book.

`bin/tags.php` has a twin under **Admin → Genres and labels**, which
does the same work with a button - the way to run it on a host with no shell.
Both read `App\Content\TagNotation`, so they cannot reach different
conclusions, and the panel is only there while there is something to clean up.

`bin/reviews.php` refuses to run without `review_blog_url` in `config.php`. It is
the only thing in the project that talks to the blog: no page loads anything from
it, and the nightly job does not call it. What it writes is the review link and,
where a post names one and the shelf does not, the ISBN. A link that points
somewhere other than the configured blog is left alone - somebody typed it.

Every script that touches the database takes `--sqlite=/path/to/file` and then
runs against a throwaway database without a `config.php` — which is also how the
development environment works. `REGAL_CONFIG=/path/to/config.php` overrides where
the configuration is read from.

### Without shell access

all-inkl offers SSH only from the Premium plan up. Everything needed to run the
site therefore works through the browser as well:

| Task | Without a shell | Why |
|---|---|---|
| Create an account | `/setup` | once, immediate |
| Import a collection | Admin → Data | once, seconds |
| Give the shelf its genres and labels from a file | Admin → Genres and labels | preview first, seconds |
| Download an export | Admin → Data | a handful of queries |
| Backup | nightly cron job | seconds |
| Take a backup off the server | Admin → Data → Backups on the server | one click per file, streamed |
| Fill in covers | **cron job only** | waits between books, takes hours |

The lookup is deliberately not reachable from the browser. It is the one task
that runs longer than any sensible time limit.

## Developing

```bash
./dev.sh
```

That writes a `config.dev.php`, creates an SQLite database, adds a local account,
imports a CSV if one is next to it, and starts the server. Or by hand:

```bash
php bin/setup.php --sqlite=/tmp/regal.sqlite --email=you@example.org --name="You"
php bin/import.php --file=books.csv --sqlite=/tmp/regal.sqlite --commit
REGAL_CONFIG=$PWD/config.dev.php php -S localhost:8931 -t public router.dev.php
```

There is no build step and no runtime dependency. That is not purism, it follows
from the hosting: with no shell there is no Composer on the server. What is needed
in the way of libraries sits ready in `public/js/`.

[ARCHITECTURE.md](ARCHITECTURE.md) is the tour of the source: what lives in
which directory and why, the path a request takes, and the order to read the
files in.

### What to keep in mind when changing things

- **Load nothing from anyone else's server.** No CDN, no web fonts, no analytics.
  More hangs on this than taste: the strict Content-Security-Policy and the fact
  that the site needs no cookie banner. The first external resource costs both.
- **All database access belongs in `app/Repository/`.** Templates hold no logic
  beyond loops and conditionals. Three files in `app/Core` and `app/Http` query
  their own tables on purpose; `layers_test` fails on anything else.
- **A time compared in PHP is written from PHP.** Not from a column's
  `CURRENT_TIMESTAMP`: the database's clock and PHP's agree only while the host
  has put them in the same time zone.
- **A session only for somebody who needs one.** It begins the first time
  something is written into it - a form's token, a message, the signed-in owner -
  so a visitor who only reads gets no cookie. Print `$csrfField` where there is a
  form; do not make a token for a page that has none.
- **A removed tag is hidden, not gone.** Its links stay so it can be restored,
  and a book arriving with the removed name from the scanner or an import gets
  one too, out of sight - otherwise restoring would leave those books out. A
  query that shows or counts tags asks `dropped_at IS NULL`, and nothing but
  *delete for good* takes a removed tag's links away.
- **`owner_id` is always part of the filter**, even while there is one collection.
- **Source and comments in English.** German belongs in the interface translations
  and in the legal texts, which are content rather than code.
- **Form fields are cleaned in one place.** `App\Core\Input` turns what was
  typed into what the database may hold. Writing a second `intOrNull` next to
  the first is how the scanner and the edit form came to disagree about whether
  a page count with a trailing space counts.
- **No colour outside `:root`.** Every colour, radius, shadow and typeface in
  `style.css` is a token, and templates carry classes rather than colours. That
  is the whole of what makes a theme a small file instead of a fork.
- **No `style` attribute, ever.** The Content-Security-Policy forbids inline
  style, and `'unsafe-inline'` for one bar would mean it for the whole site.
  Static values are utility classes; anything a page can only know while it
  renders goes through `App\Core\Styles`, which collects it into one
  nonce-bearing `<style>`.
- **Owner-written text is never HTML.** It is stored as typed and rendered by
  `App\Core\Markup`, which escapes everything before it writes a single tag. If
  you find yourself adding an HTML filter, something has gone wrong.

## Deployment

Through GitHub Actions (*Actions → Deploy → Run workflow*), not automatically on
every commit. Required secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`.

`server_dir` is **relative to where FTP logs in**, and it is the folder above
the document root — the level holding `app/` and `public/`, not `public/`
itself. An FTP user restricted to the project folder therefore uses `/`. The
workflow refuses a value ending in `public/`, which is the mistake that
publishes the whole source.

It transfers with `lftp` rather than an FTP action. The action could not open
a data connection at all: the server requires the data channel to resume the
control channel's TLS session, and the library behind it does not — the
symptom is `ECONNRESET (data socket)` after a login that worked perfectly.
There is deliberately no `--delete`; see the comments in the workflow.

The FTPS certificate is verified, so `FTP_SERVER` must be a name the
certificate covers. At all-inkl that is the server's own name
(`w0xxxxxx.kasserver.com`, shown in the KAS), not the site's domain: both reach
the same machine, but the domain fails the check and the deploy stops before
logging in. For a host that cannot pass at all, the repository variable
`FTP_VERIFY_CERT=false` turns the check off, and the password then travels to
whoever answers.

Each file is uploaded under a temporary name and renamed into place, so no file
is ever missing mid-deploy, not even `index.php` or `.htaccess`. The upload
runs in two passes: first everything that does not run (CSS, JS, fonts,
images), then the PHP, `.htaccess` and `.user.ini`, so a page never points at a
file that has not arrived yet. A second deploy started during one waits for it.

Only changed files go up. The workflow keeps a list of what it uploaded, with
checksums, as `.deployed-app` in the project folder and compares against it.
Without that list — the first deploy, or one that broke off halfway — everything
is uploaded. Tick `full` to ask for that, for instance after changing a file on
the server by hand.

The repository root is uploaded into the project folder. Never touched:
`config.php`, `storage/` and `public/covers/` — the cover photographs, which exist
only on the server.

## Data sources

| Source | For | Terms |
|---|---|---|
| [DNB](https://services.dnb.de/sru/dnb) | German titles | metadata CC0, no key needed |
| [MVB](https://portal.dnb.de/opac/mvb/cover?isbn=9783404178025) | German covers | the publishers' own files, by way of the DNB's catalogue; no key needed |
| [Google Books](https://developers.google.com/books) | English titles, covers | own key needed, free, ~1,000 requests a day |
| [Open Library](https://openlibrary.org/developers/api) | English titles, covers | open, backlink appreciated |

Covers are **downloaded and served from your own server**, not embedded. Looking
at the shelf therefore opens no connection to anyone else. Source and backlink are
stored and shown per image.

That holds for the search results too, which was not free. Letting the browser
load each candidate's cover from the catalogue is one line and does not work:
`portal.dnb.de` puts a bot check in front of a browser's first request, so the
picture arrives as a page of HTML - and arrives correctly for anyone whose
browser has been to the DNB before, which is a fault that depends on browsing
history. The server fetches them instead, all at once, and shrinks them into the
page: ten covers measured at three tenths of a second and forty kilobytes.

MVB is what makes a German shelf look finished. The DNB is complete for German
titles but holds no pictures; Google has never scanned most German books and
hands back a 300-pixel record thumbnail. Measured over 160 books that Google and
Open Library had both failed on, MVB had a cover for 143 of them, at 599 pixels
tall. It is asked first for a `978-3` ISBN and last for any other, because the
same measurement found it answering 2 times in 25 outside the German market.

Its address is not a documented interface, so treat it as a source that may one
day stop answering — the covers already stored are unaffected either way.

### Setting up a Google key

Without your own key Google Books is effectively unavailable: anonymous requests
share one daily quota, which is usually exhausted. The answer is then
`429 Quota exceeded`, citing a project number that is not yours.

1. Open [console.cloud.google.com](https://console.cloud.google.com) and create a
   project (the name does not matter).
2. Under *APIs & Services → Library*, find **Books API** and enable it. Without
   this step every key is rejected with "has not been used".
3. Under *APIs & Services → Credentials* → *Create credentials* → **API key**.
4. Restrict it: under *API restrictions* limit it to **Books API**. Under
   *Application restrictions* choose **IP addresses** and enter the server's — not
   "HTTP referrers", because the requests come from the server, not the browser.
5. Enter it in `config.php` under `google_books_key`.

The Books API is free and asks for no payment details. A newly created key answers
with `503` for a few minutes; that passes.

To find out whether it works:

```bash
php bin/check.php --key=AIzaSy...
```

The script checks all three sources and, for Google, says plainly which it is —
quota exhausted, API not enabled, or the key restricted to the wrong thing.

## Licence

Source under MIT, and that includes the default logo — [LICENSE](LICENSE) holds
the licence and nothing else, so that a machine reading it recognises what it is.
What it does not cover is in [NOTICE.md](NOTICE.md): the bundled fonts and the
cover images, which belong to their rights holders, and the name and logo of
Bücherhausen, which belong to the blog. The name "Mein Regal" is not reserved —
it is an ordinary German phrase, and your shelf is named in `config.php` anyway.
The footer credit is asked for there too, as a request rather than a condition.

Nobody else's brand ships in this repository either: an operator's own logo
lives in `public/assets/brand/`, which is not in version control.
