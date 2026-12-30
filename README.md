# zenX Attribute Stock v1.2.7

Variant stock manager for Zen Cart 2.0.0-2.2.3. Encapsulated plugin,
no core edits.

## What it does

- **Variant Stock** — every attribute-combination stock row with search
  (product name/model, variant model/barcode, product ID) and filters: low stock,
  out of stock, negative, parent quantity ≠ variant sum, orphan rows, and
  products that have attributes but no variant rows. Inline quantity,
  model/SKU, barcode and picture editing, bulk add/subtract or set, confirmed bulk delete.
- **Product Detail** — one product's variants, parent quantity vs variant
  sum with a preview-then-confirm resync, per-variant save/delete, and
  add-a-variant for any attribute combination. Each variant row's actions
  run confirm, Save, Delete in that order.
- **Define Labels** — out-of-stock labels with an admin name, shopper
  display text (`[date]` inserts the variant's back-in-stock date) and a
  colour, with assignment counts. Display text stays in the existing
  `products_options_stock_names` table so existing assignments are
  preserved; name/colour live in `zenx_attribute_stock_labels`. Assign
  per variant (Variant Stock / Product Detail / all-combinations grid),
  in bulk to ticked rows or all matching the filter, with a per-variant
  back-in-stock date and a reminder period (banner + due list).
  Shoppers see the label instead of a generic out-of-stock message on
  the product page and in the cart.
- **Variant Sales** — units/revenue per variant for presets or custom
  dates, with % qty / % revenue, optionally one product.
- **All combinations** (Product Detail) — category/product picker plus
  an Add/Set grid over every attribute combination, with a default
  model that can fill blank variant models.
- **Find Duplicate Models** — model numbers used more than once across
  base products and variant rows combined (trimmed, case-insensitive;
  a product and its own variant sharing a model counts), grouped with
  every occurrence, search by model/product name, base-vs-base /
  base-vs-variant / variant-vs-variant filters, include-disabled and
  include-blank toggles (both off by default), Edit product / Variants
  links (Variants is a filled bubble button), and CSV export of the
  matching report. Read-only.
- **Audit** — parent-vs-sum mismatches (with confirmed bulk resync),
  orphan variant/attribute rows, duplicate combinations, duplicate
  variant models/barcodes, negative stock.
- **CSV Import / Export** — export all variant stock; import with a
  dry-run preview before anything is applied (match by `pos_id`, then by
  `products_id` + `pairs`; optional creation of new variant rows).
- **Storefront hooks** — variant stock decrement on order creation
  (exactly once; parent quantity resynced to the variant sum),
  dependent attribute choices on the product page, invalid-combination
  rejection on add-to-cart, variant-aware stock lookups, keyword search
  by variant model, and optional stock messages / variant model display.
  Admin hooks restock variants when an order is deleted with restock and
  clean up variant rows when products, attributes or option values are
  deleted or copied.
- **Picture swap on attribute select** — choosing attributes swaps the
  main picture to the variant picture (per-variant picture field on
  Product Detail, CSV `variant_image`) or the chosen attribute picture
  (style 7 respected), restoring the original when the choice has none.
  Dynamic price / model / quantity updating is **not** part of this
  plugin — that is the standalone **zenX Dynamic Price Updater**
  (Tools menu), which reads the variant model/quantity from these
  tables when present but does not require this plugin.
- **Settings** — enable switch, low-stock threshold, rows per page,
  parent resync behaviour (manual preview/confirm, or automatic after
  every edit), and the storefront hook options above.

## Data compatibility

Uses the existing `products_options_stock` and
`products_options_stock_attributes` tables. The installer adds only a
nullable `pos_barcode varchar(128)` / `pos_image varchar(255)` columns if missing;
existing variant data is not migrated or rewritten. Tools that read those
tables (POS, order editing,
inventory importers) keep working. Uninstall removes the admin page and
settings only; it never drops the variant-stock tables or their data.

## Replacing legacy POSM — installer deletes other POSMs

v1.1.0 takes over the storefront/admin hooks from the legacy POSM
(Products' Options' Stock Manager) plugin. On install or upgrade the
installer:

1. carries the legacy POSM behaviour settings into their zenX
   equivalents (dependent attributes, please-choose, stock messages,
   managed/optional option types, selectors, reorder level, …),
2. then **deletes the other POSM installs**: the `zc_plugins/POSM`
   tree (all version folders), its `plugin_control` /
   `plugin_control_versions` rows, its admin page registrations, and
   its `POSM_*` configuration keys/group. Only exact known POSM
   identifiers are removed, removals are logged to
   `logs/zenx-attribute-stock-installer.log`, and it is a clean no-op
   when no POSM is present.

The `products_options_stock*` tables and all variant data (quantities,
models, barcodes) are always preserved. If legacy POSM is somehow
still enabled (e.g. reinstalled afterwards), the zenX hooks stand down
automatically so stock can never double-decrement; the admin page
warns while that is the case. POS/order-editing tools that adjust
variant rows directly keep working — zenX POS sales insert orders
without core order-creation notifiers, so they are not seen by the
storefront decrement hook.

## Install

Admin > Modules > Plugin Manager > zenX Attribute Stock > Install.
Then Catalog > zenX Attribute Stock.


## v1.2.2 (2026-12-21)

Settings tab reorganized into sections with labels left, fields right, search, collapsible sections and a sticky save bar with an unsaved-changes warning. Layout only; no setting values change.

## v1.2.3 (2026-12-21)

Dark-mode button fix: Settings Expand all / Collapse all (and all outline buttons in this admin) now have explicit light/dark background, text and border colors. CSS only.

## v1.2.4 (2026-12-21)

Variant Stock: Select all on page checkbox (header + toolbar, with
selected count), Select all matching this filter for bulk qty/delete
(recomputed server-side; Save ticked still saves this page's fields),
filter chips All / Orphaned (product gone) / Low / Out with counts,
and an orphan cleanup preview card. Red "Product #N gone" rows are
variant rows left behind when their product was deleted; cleanup
deletes only those rows, after writing a restorable SQL backup to
the logs folder (nothing is deleted if the backup cannot be
written), and needs both the confirm tick and the confirm prompt.
Variant names stored entity-encoded (1/16&quot;) now display as
1/16" instead of the literal &quot;.

## v1.2.6 (2026-12-23)

Compatibility widened to Zen Cart 2.0.0-2.2.3 (PHP 8.0+). Installer configuration key/group writes now fall back on 2.0.0 and use the 2.0.1 string-title group signature; NOTIFY_AJAX_BOOTSTRAP_SEARCH_CLAUSES and NOTIFY_HEADER_END_CHECKOUT_ONE* do not exist before 2.2 (those two hooks stay inert on older cores, core search/checkout hooks still apply; catalog auto-loader now sets classPath so the observer loads on 2.0/2.1). No settings or data changes; upgrade via Plugin Manager as usual and delete the old version folder afterwards.


## v1.2.7 (2026-12-24)
Product Detail variant table: back-in-stock date/label inputs constrained to their columns so the date no longer covers Qty; qty fully visible; table scrolls horizontally on narrow screens instead of overlapping. CSS only.


## v1.3.1 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
