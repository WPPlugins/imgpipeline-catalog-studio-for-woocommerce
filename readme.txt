=== ImgPipeline Catalog Studio for WooCommerce ===
Contributors: jrobertse
Tags: woocommerce, product-images, background-removal, catalog, alt-text
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local WooCommerce product photo auditor plus 1-click 2048x2048 1:1 studio cutouts, product-context SEO alt text, and non-destructive Undo.

== Description ==

**ImgPipeline Catalog Studio for WooCommerce** standardizes inconsistent supplier and smartphone product photos into uniform, marketplace-ready WooCommerce catalog photography. It pairs a **100% local Catalog Health Auditor** inside WordPress with optional 1-click **2048x2048 1:1 pure white studio cutouts**, WooCommerce product-context SEO alt text and clean filenames, Action Scheduler bulk queuing, opt-in Auto-Pilot, and **non-destructive 1-click Undo**.

Supplier feeds and phone photos routinely break WooCommerce shop archive grids with mismatched portrait and landscape aspect ratios, low-resolution thumbnails under 1000px, raw camera filenames (`IMG_4021.jpg`, `WhatsApp Image...`), cluttered backgrounds, and blank alt attributes. ImgPipeline Catalog Studio detects every catalog photography issue locally inside WordPress and lets you normalize flagged products onto consistent 1:1 pure white (`#FFFFFF`) or custom brand studio frames.

### Built Specifically for WooCommerce Catalogs (Not a Generic File Compressor)

Unlike general WordPress image compression plugins that only reduce file size or convert formats, ImgPipeline Catalog Studio is purpose-built for **WooCommerce product merchandising and catalog consistency**:

* **100% Local Catalog Health Auditor (Zero External Calls):** Scans your WooCommerce featured and gallery product images directly inside WordPress using native WooCommerce CRUD APIs (no account or external API call required) to flag non-square aspect ratios, low-resolution photos under 1000px, raw camera/WhatsApp/UUID supplier filenames, and missing image alt text with a store-wide Catalog Health Score and filterable diagnostics table.
* **2048x2048 1:1 Studio Product Framing:** Isolates products from cluttered backgrounds, centers each product on a uniform 1:1 square canvas (`2048x2048`, `1536x1536`, or `1024x1024`) with configurable studio margins (`5%`, `8%`, or `12%`) and Pure White (`#FFFFFF`) or custom hex brand backdrops, adds a natural studio contact shadow, and optionally normalizes uneven supplier lighting before saving cleanly as a new WordPress Media Library attachment (WebP, PNG, or JPEG).
* **Product-Context SEO Alt Text & Clean Filenames:** Uses your WooCommerce product title, category, SKU, and short description alongside the product photo to generate descriptive Google Shopping alt text and clean hyphenated image filenames automatically at zero extra credit cost.
* **Non-Destructive 1-Click Undo (Local-First, With Optional Cloud Backup Fallback):** Every studio cutout is saved as a *new* WordPress Media Library attachment. Your original Media Library file is never overwritten or deleted, and its original attachment ID and alt text are stored in product metadata.
  * **Local restore (no internet required):** As long as your original attachment remains in your WordPress Media Library, clicking **Undo** immediately re-assigns that local attachment and restores its alt text inside WordPress with zero external API calls (works completely offline or even after disconnecting).
  * **Cloud backup fallback (requires active connection):** Only if you later manually delete the original attachment from your WordPress Media Library, clicking **Undo** falls back to downloading the archived original from your connected ImgPipeline Studio account and re-importing it into your Media Library.
* **WooCommerce Action Scheduler Bulk Processing:** Queues bulk catalog fixes one product per background job via WooCommerce Action Scheduler (with a safe sequential fallback if Action Scheduler is unavailable) to avoid PHP timeouts on shared hosting.
* **Opt-In Auto-Pilot for New & Imported Products (Off by Default):** Optionally enable Auto-Pilot in **Studio & Auto-Pilot** settings so newly created or WooCommerce REST API imported products are automatically queued for studio normalization in the background.
* **Edit Product Metabox & HPOS Compatibility:** Inspect image diagnostics, compare Before & After previews side by side, and run Fix or Undo directly on the WooCommerce Edit Product screen. Declares full High-Performance Order Storage (HPOS) compatibility.

### How to Configure and Use

1. **Run Your Instant Local Audit (No Account Needed):** Open **WooCommerce > ImgPipeline Studio**. Your catalog is audited locally right away. Click any KPI card (**Health Score**, **Needs Fix**, **Non-Square**, **Low-Res <1000px**, **Missing Alt**, **Studio 1:1**) or **Raw Filenames** to filter products, or search by product name, SKU, or filename.
2. **Configure Studio Output Defaults:** Open the **Studio & Auto-Pilot** tab to choose your studio background preset (**Pure White**, **Soft Studio**, **Warm Stone**, or custom `#RRGGBB` hex), 1:1 frame margin (`5%`, `8%`, or `12%`), output format (**WebP**, **PNG**, or **JPEG**), resolution (`2048x2048`, `1536x1536`, or `1024x1024`), natural contact shadow, lighting normalization, SEO alt text and clean filename toggles, optional product gallery inclusion, and opt-in **Auto-Pilot** (off by default). Click **Save Studio Settings**.
3. **Connect for Cloud Studio Cutouts (20 Free Lifetime Cutouts):** Click **Connect Free Studio (20 Cutouts)** for 1-click store registration (no credit card required), or click **Use API Key** to link an existing ImgPipeline account.
4. **Normalize Single Products or Bulk Flagged Items:** Click **Fix Photo** on any product row (or **Fix Product Photo** inside the **ImgPipeline Studio** sidebar metabox while editing a product), or click **Fix All Flagged** in the header bar to process flagged products asynchronously in the background.
5. **Compare or Undo Anytime:** Click **Compare** on any studio-normalized product to review the Before & After result and generated SEO metadata, or click **Undo** to restore the original attachment immediately.

### Free Forever vs Optional Paid Plans

The **Catalog Health Auditor** runs 100% locally inside WordPress with zero external API calls and no account required. All plugin code is unlocked with zero paywalled local features.

When you choose to connect to the optional ImgPipeline Studio API (1-click registration, no credit card required), every WooCommerce store receives **20 free lifetime studio cutouts** (including 2048x2048 1:1 studio cutouts, SEO alt text, clean filenames, and 1-click Undo):

* **Free Forever ($0):** Unlimited local Catalog Health Audits + 20 free lifetime studio cutouts per WooCommerce store (no card required).
* **Optional One-Time Non-Expiring Image Packs:** $19 (400 cutouts), $39 (1,200 cutouts), or $79 (3,500 cutouts).
* **Optional Monthly Auto-Pilot Plans (with 2x rollover):** Starter $15/month (300 cutouts), Growth $29/month (1,000 cutouts), or Pro $59/month (3,000 cutouts).

== External services ==

The Catalog Health Auditor operates 100% locally inside WordPress without contacting any external service. This plugin connects to the external **ImgPipeline Studio API (`https://api.imgpipeline.com/api/woocommerce/*`)** strictly when a store administrator explicitly connects their store, runs studio cutout processing, restores a deleted original from cloud backup, or purchases optional studio credits:

1. **Store Connection & Balance Sync (`POST https://api.imgpipeline.com/api/woocommerce/connect` and `GET https://api.imgpipeline.com/api/woocommerce/status`)**
   * **What it is used for:** Provisions a site-scoped API token with 20 free lifetime studio cutouts (or links an existing ImgPipeline API key) and retrieves your current credit balance and plan status.
   * **When it is called:** Only when a store administrator clicks **Connect Free Studio**, **Connect Account**, or **Refresh Balance** in **WooCommerce > ImgPipeline Studio**, or returns from Stripe Checkout. Never called automatically on activation or normal page load.
   * **Data sent:** Your store site URL (`home_url`), store name, WordPress/WooCommerce/plugin versions, and an optional existing ImgPipeline API key if entered by the administrator.
   * Terms of Service: [https://imgpipeline.com/terms](https://imgpipeline.com/terms)
   * Privacy Policy: [https://imgpipeline.com/privacy](https://imgpipeline.com/privacy)

2. **Studio Cutout Processing & Product SEO Metadata (`POST https://api.imgpipeline.com/api/woocommerce/fix`)**
   * **What it is used for:** Performs background removal, 1:1 square studio framing, optional contact shadow and lighting normalization, generates product-context SEO alt text and clean filenames, and archives a copy of the original product photo for optional cloud Undo fallback.
   * **When it is called:** Only when a store administrator clicks **Fix Photo** / **Fix All Flagged**, or when an administrator has explicitly enabled the opt-in **Auto-Pilot** setting and a new WooCommerce product is created.
   * **Data sent:** The selected product image file (or public image URL), product title, category, SKU, short description, WordPress product and attachment IDs, and selected studio output settings (`background_hex`, `padding_pct`, `output_format`, `output_size`). No customer or shopper personal data is ever collected or transmitted.
   * Terms of Service: [https://imgpipeline.com/terms](https://imgpipeline.com/terms)
   * Privacy Policy: [https://imgpipeline.com/privacy](https://imgpipeline.com/privacy)

3. **Optional Cloud Original Backup Restore (`GET https://api.imgpipeline.com/api/woocommerce/backup/{backup_id}`)**
   * **What it is used for:** Downloads the archived original product photo so it can be re-imported into your WordPress Media Library when the local original attachment is no longer present.
   * **When it is called:** Never called during standard Undo when the original local attachment still exists in WordPress. Called *only* as a fallback if a store administrator clicks **Undo** after manually deleting the original local attachment from the Media Library.
   * **Data sent:** The site authorization token and the product's backup ID.
   * Terms of Service: [https://imgpipeline.com/terms](https://imgpipeline.com/terms)
   * Privacy Policy: [https://imgpipeline.com/privacy](https://imgpipeline.com/privacy)

4. **Optional Credit Top-Up Checkout (`POST https://api.imgpipeline.com/api/woocommerce/checkout`)**
   * **What it is used for:** Generates a hosted Stripe Checkout URL when a store administrator chooses to purchase optional image packs or monthly Auto-Pilot plans.
   * **When it is called:** Only when a store administrator clicks **Top Up Pack** or **Start Plan** inside the **Credits & Plans** tab.
   * **Data sent:** The site authorization token, selected plan tier identifier, and the WordPress admin return URL.
   * Terms of Service: [https://imgpipeline.com/terms](https://imgpipeline.com/terms)
   * Privacy Policy: [https://imgpipeline.com/privacy](https://imgpipeline.com/privacy)

== Installation ==

1. Ensure **WooCommerce** (7.0 or newer) is installed and active on your WordPress site.
2. Install **ImgPipeline Catalog Studio for WooCommerce** from the WordPress Plugin Directory, or upload `imgpipeline-catalog-studio-for-woocommerce.zip` via **Plugins > Add New > Upload Plugin**.
3. Activate the plugin through the **Plugins** screen in WordPress.
4. Go to **WooCommerce > ImgPipeline Studio** (or click **Open Studio** on the Plugins list) to view your instant 100% local Catalog Health Audit. If you are starting from a brand-new store with no products yet, add a WooCommerce product with a featured image and click **Rescan Catalog**.
5. *(Optional)* Visit the **Studio & Auto-Pilot** tab to adjust your studio background color, 1:1 frame margin, output format, resolution, contact shadow, lighting, SEO toggles, and opt-in Auto-Pilot setting, then click **Save Studio Settings**.
6. Click **Connect Free Studio (20 Cutouts)** to register your store in 1 click (no credit card required) or connect an existing ImgPipeline API key, then click **Fix Photo** on any product (or **Fix All Flagged**) to standardize your catalog.

== Frequently Asked Questions ==

= How is this different from a standard WordPress image compression plugin? =
Standard image compression plugins focus on reducing file size for existing photos across your Media Library. ImgPipeline Catalog Studio is built specifically for WooCommerce catalog standardization: it audits your WooCommerce product grid locally for non-square aspect ratios, low-resolution photos under 1000px, raw camera/supplier filenames, and missing alt text, then transforms messy product photos into uniform 2048x2048 1:1 studio cutouts with custom backdrop colors, grounded shadows, lighting normalization, and WooCommerce product-context SEO alt text and filenames.

= Does the Catalog Health Auditor work without connecting an account? =
Yes. The Catalog Health Auditor runs 100% locally inside WordPress with zero external API calls. It immediately scores your WooCommerce catalog and flags non-square images, low-resolution photos under 1000px, raw camera or supplier filenames, and missing alt text, even on a fresh installation with no account connected.

= How does 1-click Undo work, and does it require an internet connection? =
Every studio cutout is saved as a new WordPress Media Library attachment, leaving your original Media Library file untouched while recording its attachment ID and alt text in product metadata.
* **If your original attachment is still in the WordPress Media Library (the normal case):** Clicking **Undo** immediately re-assigns that original local attachment with zero external API calls, so it works completely offline and even if you disconnect your ImgPipeline account.
* **If you manually deleted the original attachment from the Media Library:** Clicking **Undo** automatically falls back to downloading the archived original from your connected ImgPipeline Studio account and re-importing it into your Media Library. This fallback path requires an internet connection and an active store connection.

= Is Auto-Pilot enabled automatically after installation? =
No. Auto-Pilot is strictly disabled by default. No product image is ever sent externally unless you click **Fix Photo**, run **Fix All Flagged**, or explicitly opt in to **Auto-Pilot** in the **Studio & Auto-Pilot** settings tab.

= Will bulk studio processing time out on shared hosting? =
No. Bulk catalog normalization queues one product per background job via WooCommerce Action Scheduler (with a safe sequential fallback if Action Scheduler is unavailable), preventing PHP execution timeouts and memory spikes.

= Is this plugin compatible with WooCommerce HPOS? =
Yes. ImgPipeline Catalog Studio declares full compatibility with WooCommerce High-Performance Order Storage (HPOS) and uses official WooCommerce product CRUD methods.

= What happens to my product images if I uninstall the plugin? =
All studio and original product images remain untouched in your WordPress Media Library. Uninstalling cleanly removes only plugin settings, audit cache transients, and pending background actions.

== Screenshots ==

1. 100% local WooCommerce Catalog Health Audit flagging non-square aspect ratios, low-resolution images, raw filenames, and missing alt text.
2. One-click 2048x2048 1:1 pure white studio cutout with side-by-side Before and After preview inside WooCommerce.
3. Automatic product-context SEO alt text, clean product image filenames, and metadata generated alongside every studio cutout.
4. Studio output settings, opt-in Auto-Pilot for new products, and non-destructive 1-click original image Undo.

== Changelog ==

= 1.0.0 =
* Initial release of ImgPipeline Catalog Studio for WooCommerce.
* Added 100% local Catalog Health Auditor flagging non-square ratios, low-resolution images, raw camera/supplier filenames, and missing alt text across WooCommerce featured and gallery images.
* Added 1-click free store connection (20 lifetime studio cutouts) and existing ImgPipeline API key connection.
* Added non-destructive 2048x2048 1:1 studio cutout pipeline with WebP/PNG/JPEG output, customizable background color, margin padding, contact shadows, lighting normalization, and included WooCommerce product-context SEO alt text and clean filenames.
* Added non-destructive local-first 1-click Undo (offline when the local attachment remains in Media Library) with optional cloud backup restore fallback if the local original was deleted.
* Added WooCommerce Action Scheduler bulk processing queue with graceful sequential fallback.
* Added opt-in Auto-Pilot (disabled by default) for newly created or REST-imported WooCommerce products.
* Added per-product Edit Product metabox with Before & After comparison preview and full WooCommerce HPOS compatibility.
