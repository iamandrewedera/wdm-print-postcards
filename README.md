# WDM Print Postcards

Prints postcard labels for WooCommerce orders. Adds a **Print Cards** tab to the Postcards admin page (or ships its own standalone page when the parent Postcards plugin is not active).

## What's included

- **Print Cards tab** — hooked into `wdm-postcards` via `wdm_postcards_admin_tabs` / `wdm_postcards_admin_tab_content`
- **Standalone fallback** — a `Products → Print Postcards` submenu is registered automatically when the `WDM_Product_Type_Postcard` class isn't present
- **Print layout** — one page group per product size, per-product inline CSS calculated from the product's stored mm dimensions
- **Message override** — admin can edit any card inline and save the change without touching the customer's original order note
- **Batch "mark as printed"** — timestamps every visible card in one AJAX call
- **Print flow** — opens a minimal pop-up window containing only the cards + stylesheet, so WordPress admin chrome can never push a trailing blank page onto the print job
- **Screen scale + per-card font size** — adjust the on-screen preview without affecting the printed output

## Requirements

- WooCommerce (enforced via `Requires Plugins` header; admin notice + early return if inactive)
- WordPress capability `manage_woocommerce` for all admin actions and AJAX endpoints

## Filters (query string)

| Param | Values | Purpose |
|---|---|---|
| `print_mode` | `all` \| `notprinted` \| `order_range` | Which cards to render (default: `notprinted`) |
| `print_date` | free text | Matches the order's `_delivery_date` meta exactly (after `trim`) |
| `print_from` | int | Lower bound on order ID when mode is `order_range` |
| `print_to` | int | Upper bound on order ID when mode is `order_range` |

The form only queries orders in status `processing`, `on-hold`, or `pending`.

## Postcard item eligibility

A WooCommerce order line item is included when **all** of the following are true:

1. The item meta `Postcard type` is one of `free` or `art` (a value of `none` — or anything unrecognised — is skipped)
2. The resolved message is non-empty. The resolved message is `_wdm_postcard_message_override` when set, otherwise the `Postcard message` item meta

Cards are then grouped by `product_id` and sorted by `order_id` ascending within each group.

## Product meta read from WooCommerce products

| Key | Default | Notes |
|---|---|---|
| `_postcard_width_mm` | `100` | Card width in millimetres |
| `_postcard_height_mm` | `150` | Card height in millimetres |
| `_postcard_label` | product name | Overrides the label shown in the card header |

Dimensions ≤ 0 fall back to the defaults above. All mm values pass through `convert_size()`, which mirrors the original PHP helper: `intval( $mm * 3.365 ) . 'px'`.

## Order-item meta written by this plugin

| Key | Written by | Description |
|---|---|---|
| `_wdm_postcard_printed` | `wp_ajax_wdm_mark_postcards_printed` | Unix timestamp (via `current_time( 'timestamp' )`) marking when the card was printed |
| `_wdm_postcard_message_override` | `wp_ajax_wdm_save_postcard_message` | Admin-edited postcard message. Empty string deletes the meta and reverts to the customer's original message |

## Layout formulas (per-product inline CSS)

Every product size emits one block of CSS scoped to `.wdm-pcard.product-{id}`. All values are computed from the raw mm dimensions and then passed through `convert_size()`:

| Selector target | Formula |
|---|---|
| card `width` | `width_mm + 8` |
| card `height` | `height_mm + 5` |
| card `margin-left` | `5` (constant) |
| `.wdm-pcard__body` `width` | `width_mm - 3` |
| `.wdm-pcard__body` `height` | `height_mm - 5` |
| `.wdm-pcard__corn-rt` / `-rb` `margin-left` | `width_mm + 5` |
| `.wdm-pcard__corn-rb` / `-lb` `margin-top` | `height_mm + 2` |

## AJAX endpoints

Both require `manage_woocommerce` and the `wdm_print_postcards` nonce.

| Action | POST params | Effect |
|---|---|---|
| `wdm_mark_postcards_printed` | `items[]` (order item IDs) | Sets `_wdm_postcard_printed` = now on each item; returns count |
| `wdm_save_postcard_message` | `item_id`, `message` | Sets or clears `_wdm_postcard_message_override` on a single item |

## Assets

Enqueued as `wdm-print-postcards` on:
- The `wdm-postcards` admin page when the active tab is `print` (via `wdm_postcards_admin_enqueue_assets`)
- The standalone fallback page (`?page=wdm-print-postcards`)

Localised as `wdmPrintPostcards`: `ajaxUrl`, `nonce`, `confirmMark`, `markedMsg`, `cssUrl` (used to inject the stylesheet into the print pop-up window).

## File overview

```
wdm-print-postcards/
├── wdm-print-postcards.php              # Plugin bootstrap + WooCommerce gate
├── README.md
├── includes/
│   └── class-wdm-print-postcards.php    # Tab integration, query, render, AJAX
└── assets/
    ├── css/
    │   └── print-postcards.css
    └── js/
        └── print-postcards.js           # Scale, font +/-, print pop-up, save, mark-printed
```
