# The website dashboard (phases W1 to W3)

Admin > Dashboard. Seven tabs, a "Needs attention" strip, and Today / 7 days / 30 days / custom dates (up to 366 days). Orders, money, products and
delivery come from the shop's own database (W1); visits from Google Analytics and behaviour from Microsoft Clarity (W2); Google search, page speed and Meta ads from Search Console, PageSpeed and Meta (W3).
A service without its keys says "Not connected yet".

- **Who sees it:** full admins only (users with no role). Staff with a role get a plain welcome with no figures, whatever their permissions. Before this, every
  staff login could see total sales.
- **Keys are optional.** Without them the shop's own figures all work. See the two sections on keys below. `DASHBOARD_RETURN_COST` is optional too: a returned parcel
  costs ৳100 unless it is set.
- **Look:** light or dark with the admin's own theme switch (user menu, top right), across the whole width beside the menu. The colours are in
  `resources/views/filament/dashboard/styles.blade.php`: one list for light, one for dark, the same gold in both.
- **The admin menu** can be folded to its icons on a desktop (arrow beside the logo). Each browser remembers it; a phone keeps its own sliding menu.
- **Two parts:** the API (this repository) and a small storefront update. Views, adds to cart and site searches are counted from the moment the storefront update is live;
  there is no history from before.

## Google Analytics and Clarity (W2)

Three lines in `.env` on the server (never in git, never in a chat):

```dotenv
GOOGLE_DASHBOARD_KEY_FILE=/full/path/outside/the/website/key.json
GA4_PROPERTY_ID=
CLARITY_API_TOKEN=
```

- **Google:** in a Google Cloud project with the **Google Analytics Data API** enabled, make a service account and a JSON key for it. Put the file outside the website and project
  folders with `chmod 600`. Give the account's email the **Viewer** role on the GA4 property. `GA4_PROPERTY_ID` is the property's number, not the `G-...` id.
- **Clarity:** Settings > Data Export > Generate new API token (needs a project admin).
- Then `php artisan optimize:clear`, `php artisan dashboard:check` (tries each one, never prints a key) and `php artisan dashboard:sync --force` (fills the page now instead of within 15 minutes).

How it works:

- **The page never waits for either.** `dashboard:sync`, on the existing cron line, asks Google every 15 minutes for Today, 7 days and 30 days, and Clarity once a day just after midnight
  in Dhaka. The answers are kept in the table `dashboard_snapshots`. Custom dates are fetched after the page has opened, then kept.
- **Live visitors** are asked for only while someone has the dashboard open: one shared question every 30 seconds, however many people look.
- **When one fails**, the last good figures stay with "updated ..." and, when they are too old (45 minutes for Google, 36 hours for Clarity, 2 minutes for the live count), a **Stale** badge and the reason.
  The log gets one line for each new reason.
- **Read only.** Google is asked with the `analytics.readonly` scope; Clarity's export can only read. No visitor is stored: only totals, and page addresses without their query.
- **Clarity allows 10 calls a day.** The shop makes 2 a day and never more than 8 in 24 hours, failed ones and `dashboard:check` (1 call) included.

| Figure | Rule |
| --- | --- |
| Visitors, sessions, page views | Google Analytics. Google leaves out people who block it or refuse analytics cookies, and is a few hours behind |
| Changes on those | When the dates end today: the full days up to yesterday against the same days before. Today alone is not compared |
| Engaged sessions | Google's own rule: 10 seconds or longer, or two pages, or a key event |
| Conversion rate | Orders that were not cancelled (the shop's own count) ÷ Google's sessions |
| Shopping funnel | People, from Google's `view_item`, `add_to_cart` and `begin_checkout`. Its purchases are not used: a bKash, Nagad or Rocket order sends Google none. Orders are the shop's own |
| Where visitors come from / where orders come from | Two tables on purpose: Google sorts visits, the shop sorts orders by the campaign tags on them, and the two do not match line by line |
| Live | People in the last 30 minutes, and page titles (Google gives no addresses there) |
| Clarity figures | Each day covers the 24 hours before it was read. History starts the day the token was added. Rage clicks are per page: Clarity's export does not say on which button |
| Alerts | Visits, or visits from Google search, 15% or more down on the week before (from 50 sessions); a page with rage clicks in 5 or more visits in a week |

## Search Console, PageSpeed and Meta ads (W3)

```dotenv
GSC_SITE_URL=https://example.com/
GSC_OAUTH_CLIENT_ID=
GSC_OAUTH_CLIENT_SECRET=
PAGESPEED_API_KEY=
META_ADS_ACCESS_TOKEN=
META_AD_ACCOUNT_ID=act_
META_ADS_BDT_RATE=
```

Each service works without the others. `PAGESPEED_URLS` is optional: up to four pages with a comma between them; without it the homepage, the shop page and the product most visits start on.

- **Search Console** is connected with a button, because it does not take the service account:
  1. Google Cloud > Google Auth Platform: set up the consent screen (External), add the scope `https://www.googleapis.com/auth/webmasters.readonly`, then Audience > **Publish app**.
     While the app is "Testing", Google ends every connection after 7 days; the dashboard warns when that is so.
  2. Clients > Create client > **Web application**. The redirect address is `APP_URL` + `/admin/search-console/callback`; the SEO tab and `dashboard:check` show it exactly.
  3. After the `.env` lines: Dashboard > SEO > **Connect Search Console**, with the Google account that owns the property. Google shows a warning that the app is not verified; for the owner's
     own account that is expected.
- **PageSpeed:** enable the PageSpeed Insights API and make an API key limited to it (and to the server's IPv4 address; the shop always asks over IPv4).
- **Meta ads:** a system user with **View performance** on the ad account, and a token with `ads_read` only. Not the Conversions API token. `META_ADS_BDT_RATE` is the taka for one unit of the account's currency.
- Then `php artisan optimize:clear`, `php artisan dashboard:check`, connect, `php artisan dashboard:sync --force` and `php artisan dashboard:speed --all`.

How it works:

- **The connection** is Google's OAuth with one scope, reading only. The lasting token is encrypted with the application key in the table `dashboard_connections`, never in `.env`, a log or a page. Only a full
  admin can connect, and only the admin who pressed the button can finish it, within 15 minutes. **Disconnect** ends it at Google and deletes the token and the saved search figures. When Google has
  ended it, the dashboard says so and stops asking. A changed `APP_KEY` means connecting again.
- **How often:** Search Console every 6 hours, Meta every hour, both in `dashboard:sync`. PageSpeed in `dashboard:speed`, hourly at :07, one page a run and each page once a day, because Google takes up to a
  minute for a page.
- **Pages in Google:** Search Console has no list of indexed pages to download, so each address in the shop's live `sitemap.xml` is looked up: at most 20 a run, each again after three days, up to 1,000 pages.

| Figure | Rule |
| --- | --- |
| Google clicks, times shown, click rate, position | Search Console, finished days only: Google is two to three days behind. "Last 7 days" are the newest seven finished ones, and so is "Today", which Google does not have yet |
| Search terms | Google leaves out rare searches, so they add up to less than the total |
| Almost on page 1 | Average position 8 to 20, shown 10 times or more, most shown first |
| Revenue from Google search | Not shown: a visit from Google search leaves no tag on an order |
| Page speed | Load, shift and response of real visitors over 28 days when Google has enough of them, for the page or the whole site; otherwise Google's own test. The score is always the test |
| Ad spend | Meta's, in the account's currency × `META_ADS_BDT_RATE`. Days are those of the ad account's time zone |
| Orders and revenue of a campaign | The shop's own: `utm_campaign` is the campaign's name (capitals do not matter) or number, unless `utm_source` is another platform. Same revenue rule as everywhere. Cancelled orders are left out here, while "Orders by campaign (UTM)" counts every order. Campaigns with one name are one line |
| Return on ad spend | That revenue ÷ spend. Green from 5×, yellow from 2×, red below. Meta's own figure stands beside it; it also counts people who only saw an ad |
| Alerts | Search Console needs connecting again; a campaign that spent ৳1,000 or more in 7 days and brought back less (not when no order carries a campaign name) |

## Deploy: API (first)

> The live server gets its updates as zip packages, each with its own README. **Do not use the `git pull` and `git checkout` steps below there**: its git version is
> older than its files. They are for a server that is updated with git.

About a minute; no maintenance mode needed. No new Composer package, no `.env` change, no new cron line.

1. Settings > System health > **Back up now**.
2. On the server:
   ```bash
   cd /path/to/api
   git log -1 --format=%h        # write this down: it is the version to go back to
   git pull origin main
   php artisan migrate --force
   php artisan optimize:clear
   ```
   The migration only adds three small tables (`product_daily_counts`, `search_daily_counts`, `shop_daily_counts`). Nothing existing is changed.
3. Check: open Admin > Dashboard and each tab. Then sign in as a staff user with a role: only "Welcome" shows.

## Deploy: storefront (second)

The order matters little (a storefront that is ahead of the API is simply ignored), but API first means nothing is missed.

1. Keep a copy of what is live now: in the file manager, zip the files of the main domain's folder, **leaving out** the `api`, `storage` and `admin` links.
2. Build, on the computer you usually build on:
   ```bash
   git pull origin main
   npm ci
   NEXT_PUBLIC_SITE_URL=https://anaizanest.com NEXT_PUBLIC_ALLOW_INDEXING=true NEXT_PUBLIC_API_URL=https://api.anaizanest.com/api npm run build
   ```
   In Windows PowerShell set each one first: `$env:NEXT_PUBLIC_SITE_URL="https://anaizanest.com"` and so on, then `npm run build`.
3. Zip the **contents** of `out/` (with `.htaccess`) and upload to the main domain's folder as always. Do not delete `api`, `storage` or `admin`.
4. Check: open a product on the shop in a private window and search for something. Admin > Dashboard > Products shows the view and the search.

## Roll back: storefront

Upload the copy from step 1. Counting stops; nothing else changes. The API can stay as it is.

## Roll back: API

```bash
cd /path/to/api
git checkout <the version you wrote down>
php artisan optimize:clear
```
The old Dashboard is back. The three new tables can stay: the old code never looks at them, and the counts are kept for next time. To go forward again:
`git checkout main && php artisan optimize:clear`.

Only if you want the tables gone too (this deletes the counts), run this **before** the `git checkout`:
```bash
php artisan migrate:rollback --step=1 --path=database/migrations/2026_12_28_100000_create_dashboard_counts.php --force
```
No order, customer or product is touched by either, so the database backup is only a safety net.

## What each figure means

| Figure | Rule |
| --- | --- |
| Orders | Every order placed on this website in the dates, any status. Orders brought over from the old site are left out |
| Revenue | Orders that are Processing, Shipped or Delivered, less those the courier returned. The order total, delivery fee included |
| Avg. order value | Revenue ÷ the orders in it |
| New / returning customers | People who ordered in the dates (not cancelled). New: their first order ever, the old site's orders included |
| Repeat rate, lifetime value | All time, **with** the old site's orders. Repeat: 2 or more orders that were not cancelled. Value: revenue ÷ customers who bought |
| Checkout → order | Orders ÷ visits to the checkout. The shop counts a visit only while no contact details are filled in, so read it as an estimate; a dash means the count was too low to be right |
| Delivered, returned | Shares of parcels that have **finished** (delivered + returned). Parcels on their way are "Still open" |
| Money lost on returns | Returned parcels × `DASHBOARD_RETURN_COST` |
| Avg. delivery time | From courier booking to delivery. Deliveries only noticed later are left out |
| Areas with the most returns | Thanas with 10 or more finished parcels, over the chosen dates or the last 90 days, whichever is longer |
| Orders refused | Tries to order by someone on the blocked list. Counted from this update on; the same person trying three times is three |
| Views, adds to cart | Once per product per visit. Known bots are left out |
| View → buy | Orders ÷ views, from 50 views. Green from 2%, yellow from 1%, red below. Only days on which views were counted |
| Site searches | Once per term per visit. A search that looks like an email address or a phone number is never sent or kept. "No results" is judged on the plain shop search, without filters |
| Channels | From the campaign tags and ad click ids on the order. No tag: "Direct or unknown", which includes Google search |
| Compared with | The same number of days just before. When the dates end today, up to the same time of day |

Dates are Dhaka calendar days. The best sellers and campaign lists follow the same rules, so their numbers can be a little lower than on the old Dashboard, which also counted
cancelled and imported orders.

## For the developer

- The page is `App\Filament\Pages\Dashboard`; the rules are in `App\Support\Dashboard` (`PeriodOrders` holds the revenue rule, `ShopCounts` the counting).
- Only the open tab is worked out. If a figure cannot be read, that part says so, the reason goes to the log and the rest of the admin works.
- `POST /api/shop-events` takes `{type: product_view|add_to_cart, product_id}` or `{type: search, term, results}` and answers 204. 120 a minute per address; at most 500 different
  search terms a day; dropped after 1.5 seconds when the database is busy. Only daily totals are stored. `system:tidy` removes counts older than 800 days.
- Outside services: `App\Support\Dashboard\Sources` (`GoogleAccount` signs in, `GoogleAnalytics` and `Clarity` ask, `SearchAccount` and `SearchConsole`,
  `PageSpeed` and `MetaAds` likewise; `Snapshots` keeps the answers and makes sure only one request asks at a time; `SavedRanges` holds the rules for a range of dates). `VisitFigures`, `LiveFigures`, `BehaviourFigures`, `SearchFigures`, `SpeedFigures` and
  `AdFigures` make them into what the page shows. Timeouts: 3 seconds to connect, 8 in all (Clarity 12, a page lookup 15, PageSpeed 55).
- `system:tidy` removes saved days older than 800 days and custom dates not looked at for a week.
- Tests: `php artisan test tests/Feature/Dashboard`. No test calls the real services.
