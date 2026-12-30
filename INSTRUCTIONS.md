# zenX Attribute Stock — Instructions

1. Copy `ZenxAttributeStock` into `zc_plugins/`.
2. Admin > Modules > Plugin Manager: install **zenX Attribute Stock**.
3. Use **Catalog > zenX Attribute Stock**. Settings live on its Settings tab and in
   Configuration > zenX Attribute Stock.

Notes:

- Existing variant-stock data is used as-is. The installer adds only a
  nullable per-variant `pos_barcode` column/index if missing.
- On Product Detail each variant row's actions are confirm, Save, Delete
  in that order; Delete still needs the confirm box ticked.
- Resync sets a product's parent quantity to the sum of its variant
  quantities. It always shows a preview and needs confirmation, unless
  "automatically after every variant edit" is chosen in Settings.
- **Find Duplicate Models** lists models used more than once across base
  products and variant rows. Enabled products only and blank models excluded
  by default; tick the boxes to include them. Search/filter, then use
  Edit product (base model) or Variants (variant model) to fix a duplicate.
  The CSV export covers the matching report.
- CSV import always previews first. Only `quantity`, `variant_model` and
  `variant_barcode` are written; new rows are created only if you tick
  that option. (`barcode` is also accepted as the import column name.)
- **Installer deletes other POSMs.** Installing/upgrading v1.1.0 carries
  the legacy POSM settings into zenX, then deletes the other POSM
  installs (plugin tree, plugin registration, admin pages, POSM config
  keys). Variant-stock tables and data are preserved; removals are
  logged to `logs/zenx-attribute-stock-installer.log`. Back up first if
  you might want the old plugin back.
- Storefront hooks (variant decrement, dependent attributes, stock
  messages) are under Settings. If legacy POSM is ever re-enabled, the
  zenX hooks stand down automatically — no double decrement.
- Uninstalling zenX Attribute Stock never deletes variant-stock data.


## v1.1.1 (2026-12-21)

Settings tab reorganized into sections with labels left, fields right, search, collapsible sections and a sticky save bar with an unsaved-changes warning. Layout only; no setting values change.

## v1.1.2 (2026-12-21)

Dark-mode button fix: Settings Expand all / Collapse all (and all outline buttons in this admin) now have explicit light/dark background, text and border colors. CSS only.

## v1.1.3 (2026-12-21)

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

## v1.1.4 (2026-12-21) — Define Labels + parity pass

- **Define Labels tab**: label name (admin), display text (shoppers,
  `[date]` = the variant's back-in-stock date), colour, assignment
  counts. A label in use cannot be deleted. Existing labels and
  assignments are preserved.
- **Assign labels**: per variant dropdown + back-in-stock date on
  Variant Stock and Product Detail; tick rows (or Select all matching)
  and use **Apply label** in the toolbar. Shoppers see the label on the
  product page and in the cart when the variant is out of stock.
- **Back-in-stock reminder**: Settings > General, days before the date
  (0 = off). Due variants are listed on Define Labels and highlighted.
- **Variant Sales tab**, **category/product picker** and
  **all-combinations Add/Set grid** on Product Detail, and a
  **duplicate-model policy** (allow / report / disallow) in Settings.
- CSV export/import now carries `oos_label_id`, `oos_label` and
  `back_in_stock_date`.


## v1.1.5 (2026-12-24)
Product Detail variant table: back-in-stock date/label inputs constrained to their columns so the date no longer covers Qty; qty fully visible; table scrolls horizontally on narrow screens instead of overlapping. CSS only.
