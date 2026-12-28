# The website dashboard (phase W1)

Admin > Dashboard. Seven tabs, a "Needs attention" strip, and Today / 7 days / 30 days / custom dates (up to 366 days). W1 uses only the shop's own database.
Google Analytics and Clarity come in W2; Search Console, PageSpeed and Meta ads in W3. Until then those places say "Not connected yet".

- **Who sees it:** full admins only (users with no role). Staff with a role get a plain welcome with no figures, whatever their permissions. Before this, every
  staff login could see total sales.
- **No key is needed.** `DASHBOARD_RETURN_COST` is optional: a returned parcel costs ৳100 unless it is set.
- **Look:** light or dark with the admin's own theme switch (user menu, top right), across the whole width beside the menu. The colours are in
  `resources/views/filament/dashboard/styles.blade.php`: one list for light, one for dark, the same gold in both.
- **The admin menu** can be folded to its icons on a desktop (arrow beside the logo). Each browser remembers it; a phone keeps its own sliding menu.
- **Two parts:** the API (this repository) and a small storefront update. Views, adds to cart and site searches are counted from the moment the storefront update is live;
  there is no history from before.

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
- Tests: `php artisan test tests/Feature/Dashboard`.
