=== Storedash Helper ===
Contributors: TODO_WPORG_USERNAME
Tags: woocommerce, webhooks, abandoned-cart, waitlist, rest-api
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 6.0.0
WC tested up to: 10.9
Stable tag: 1.44.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Companion plugin for the Storedash app: enhanced WooCommerce REST endpoints and outbound webhooks for carts, waitlists, opt-ins and orders.

== Description ==

Storedash Helper is a companion plugin that connects your WooCommerce store to
the Storedash app. It provides:

* Enhanced REST API endpoints (registered under the `storedash/v1` namespace) for
  products, orders, coupons, media, discounts, brands and shipment tracking.
* Real-time outbound webhooks for cart, waitlist/back-in-stock, marketing opt-in,
  product enquiry and order events.
* Cart tracking with token-based abandoned-cart recovery.
* Product waitlist and back-in-stock notifications.
* Product enquiry forms.
* Brand taxonomy management.
* A discount engine with BOGO, quantity-based and dynamic pricing rules that
  integrates with the WooCommerce Store API for block-based cart and checkout.
* An integration framework for shipping providers.
* WooCommerce High-Performance Order Storage (HPOS) and cart/checkout blocks
  compatibility.

Privileged REST endpoints authenticate with a real WooCommerce REST API consumer
key/secret requiring the `manage_woocommerce` capability, and outbound webhooks
are signed with a constant-time HMAC signature. Only two routes are public: the
version-free `storedash/v1/ping` onboarding check and the token- and
rate-limited cart-recovery endpoint.

The plugin requires an active Storedash account at [storedash.app](https://storedash.app).

The admin interface bundles the [Inter](https://rsms.me/inter/) typeface, licensed
under the SIL Open Font License 1.1 (see `assets/fonts/OFL.txt`).

== Installation ==

1. Ensure WooCommerce 6.0 or later is installed and active.
2. Upload the `storedash` folder to the `/wp-content/plugins/` directory, or
   install the plugin through the WordPress plugins screen.
3. Activate the plugin through the 'Plugins' menu in WordPress.
4. Complete the connection setup from your Storedash account. Storedash
   provisions a WooCommerce REST API consumer key and configures the outbound
   webhook URLs.
5. Verify connectivity by requesting `GET /wp-json/storedash/v1/ping`.

Requires PHP 7.4 or later, WordPress 5.8 or later, and WooCommerce 6.0 or later.

== Frequently Asked Questions ==

= How do I get updates? =

Like any other plugin: WordPress shows "Update available" on the Plugins screen when a new release is published, and you update with one click. You can also enable auto-updates for it. New releases are published at https://github.com/hafsteinnvidar/storedash-wp-helper/releases.

= Does this plugin require WooCommerce? =

Yes. WooCommerce must be installed and activated for Storedash Helper to work.

= Do I need a Storedash account? =

Yes. This is a companion plugin. It exposes endpoints and webhooks consumed by
the Storedash app and does not send any data until you connect it to your
Storedash account during setup.

= How are the REST endpoints secured? =

Privileged endpoints require a WooCommerce REST API consumer key/secret belonging
to a user with the `manage_woocommerce` capability, verified with a constant-time
comparison. The only unauthenticated routes are the `storedash/v1/ping`
onboarding check (which exposes no version information) and the token- and
rate-limited cart-recovery link endpoint. Webhooks are signed and verified with a
constant-time HMAC signature.

= Is HPOS (High-Performance Order Storage) supported? =

Yes. Storedash Helper fully supports both the legacy post-based storage and the
new HPOS custom order tables.

= Does this plugin work with WooCommerce block-based checkout? =

Yes. The discount engine integrates with the WooCommerce Store API for
block-based cart and checkout.

= Can I change or disable the webhook endpoints? =

Yes. No outbound data is sent until you connect the plugin to your Storedash
account (both a store ID and a webhook signing secret must be present). Once
connected, each event type posts to a default Storedash endpoint, and every
outbound webhook URL is a WordPress option you can change to point at your own
endpoint, or clear (set empty) to disable that outbound call entirely. The
options are listed in the "External services" section below.

== External services ==

Storedash Helper is a companion plugin for the Storedash platform. To provide its
cart-recovery, waitlist, enquiry and live-chat features it transmits store and
customer data to Storedash-operated services. You must have a Storedash account,
and the plugin does not send any data until you connect it to that account during
setup.

Services operated by Storedash:

1. Storedash Webhook Intake — https://webhooks.storedash.io
   - Data sent: when cart tracking is enabled, abandoned/converted cart data
     including the shopper's email, name, phone, cart line items and totals; when
     a shopper joins a product waitlist or submits a product enquiry or marketing
     opt-in, their name, email, phone and message; the related product and store
     identifiers.
   - When: cart data is sent automatically as shoppers interact with the
     cart/checkout (only when cart tracking is enabled); waitlist, opt-in and
     enquiry data are sent when a shopper submits the respective form.
   - Configurable: each event type posts to a user-configurable option URL,
     defaulting to a `https://webhooks.storedash.io/` endpoint —
     `woodash_cart_webhook_url` (cart), `woodash_optin_webhook_url` (opt-in),
     `storedash_waitlist_webhook_url` (waitlist), `storedash_enquiry_webhook_url`
     (enquiry). You may point these at any endpoint you control, or clear an option
     (set it empty) to disable that call. No data is sent until the store is
     connected (store ID + webhook secret present).

2. Storedash App / Authentication — https://app.storedash.io
   - Data sent: OAuth connection parameters and store identifiers during initial
     setup, and health/diagnostic checks you trigger from the admin screen.
   - When: during onboarding and when you run diagnostics.
   - Account emails: when a shopper asks for a new password or creates an account,
     their email address, first name, user ID and the link for the email (which can
     contain a password reset key) are sent, so Storedash can send the email in
     your store's design. Staff accounts are never included. If Storedash does not
     send the email, WordPress sends its own. Set the `storedash_account_email_url`
     option to an empty value to turn this off.

3. Storedash Live Chat — https://storedash-chat-service-5nte2.ondigitalocean.app
   - Data sent: the plugin loads the chat widget script and passes your store id;
     chat content is then handled by the Storedash chat service.
   - When: on storefront pages, only when a store id is configured. The service
     URL is overridable via the `storedash_live_chat_url` option.

Your use of these services is subject to the Storedash Terms of Service
(https://storedash.app/terms) and the Storedash Privacy Policy
(https://storedash.app/privacy).

== Changelog ==

= 1.44.0 =
* New: "Reset password" and "New account" emails to your customers can now be sent by Storedash, in your store's own email design. This is on when "Send emails from Storedash" is on and your email domain is verified. You can turn each one off in Storedash under Settings > Emails.
* If Storedash cannot send one of these emails, WooCommerce sends its own, as before. Staff accounts always get the normal WordPress email.

= 1.43.1 =
* Fixed: Checkout no longer risks an error when another plugin adds order lines in a non-standard way.

= 1.43.0 =
* New: Storedash can now tell which products in an order were on backorder, for products set to "Allow" as well as "Allow, but notify customer". This is used by the new "Order with backorder" email, which you turn on in Storedash under Settings > Emails.

= 1.42.0 =
* Fixed: Customers can now log in on custom storefronts when their password contains a quote or a backslash.
* Fixed: When an order is paid with store credit and gift cards, the credit is now used first, and gift cards in the order they were added.
* Fixed: Store credit and gift cards used on the first order of a subscription no longer give a discount on every renewal.
* Fixed: Removing or lowering the store credit on an order now gives that credit back to the customer.
* Fixed: Store credit earned on an order is now taken back when the order fails, and refunds take back the right amount in more cases.
* Fixed: Claiming credit for past orders can now be tried again with the same link if something goes wrong.
* Fixed: "Place order" now waits until the customer's store credit choice is saved.
* Fixed: The Smart Coupons balance in Storedash now follows the coupon's expiry time and usage limit.
* Improved: Store credit texts at checkout are now also in Icelandic.
* Improved: Deleting a refund that changed a customer's store credit now adds a note to the order, because the credit is not corrected automatically.

= 1.41.0 =
* New: Staff can see the full code of a gift card in Storedash, to write it on a paper card. Storedash keeps a record of who looked and when.

= 1.40.0 =
* New: Custom storefronts can now have a page where customers type in their gift card code, see how much is left and add the card to Apple Wallet. Wrong codes are limited the same way as at checkout.
* Improved: When a new customer claims credit for past orders, orders that are still on their way are included too. That credit arrives when the order is completed.
* Improved: A credit rule with a start and end date now looks at when the order was placed, not when it was completed.
* Fixed: If store credit or a gift card cannot be used at checkout, its discount is now always taken off the order.
* Fixed: Paying again for a failed order now holds the store credit before the payment is taken.
* Fixed: Deleting an unpaid order gives the store credit it held back to the customer.
* Fixed: Orders paid partly with store credit now earn the right amount when they also include gift cards, sale items or shipping.
* Fixed: A guest cart no longer shows up as abandoned after the customer logs in.

= 1.39.0 =
* New: Free gift promotions. Set them up in Storedash: when a customer buys a number of items or spends a set amount (on the whole store, or on chosen products, categories, tags or brands), a free gift is added to their cart automatically.
* The gift only stays while it is in stock. When it sells out, the promotion turns itself off and the texts go away; it comes back on its own when you restock.
* The cart shows how far the customer is from the gift (for example "Add 1 more item and get the Tote bag free"), and you can write these texts yourself.
* You can also show a promo box on product pages: above the add to cart button, after the price, after the short description or after the description.

= 1.38.0 =
* Rewards credit (off by default): claiming credit for earlier guest orders now needs the customer to be logged in to their account and confirm. Opening the emailed link alone no longer claims anything, so the orders can only go to the account the link was sent for.
* Rewards credit: new setting to choose whether customers can pay for gift cards with Rewards credit (allowed by default).
* Gift cards: when "Refund credit as credit" is off, refunding a gift card bought partly with Rewards credit now only takes back the part the customer gets refunded.
* Frequently bought together: when your store's rules stop the bundle from being added (for example a required product option), the shopper now sees why instead of "Could not add to cart".

= 1.37.0 =
* Rewards credit: credit now belongs to the customer's account. Guest orders no longer earn credit.
* Rewards credit (off by default): customers who create an account can claim credit for their earlier guest orders from an emailed link.
* Discounts: scheduled and ended sales are now respected in the cart, sale badges show correctly on variable products, and the quantity price table matches what the cart charges.
* Gift cards: refunding an order paid with Rewards credit or a 100% coupon now takes back the gift cards it bought. Gift cards are now issued once an order is paid, not when it only reaches "Processing" unpaid (for example Cash on Delivery).
* Frequently bought together: the bundle button now works with variable products and follows your store's add-to-cart rules (required options, purchase limits). Add-ons that need options chosen first are no longer offered in the bundle.
* Abandoned carts: paid and emptied carts are no longer reported as abandoned, and a recovery link for a cart that was already paid opens the store instead of refilling the cart.
* Back in stock: variations whose stock is managed on the main product now send restock alerts, and signing up again updates the shopper's marketing choice.
* SEO: fixes to product page titles and descriptions, product schema for variations, sitemaps and redirects for trashed or restored pages.
* Webhooks you set up for other services now also fire for changes made in Storedash.
* Security: stricter checks on API keys and on form and API input.
* After a plugin update, the database update now runs once instead of on several page loads at the same time.

= 1.36.0 =
* Rewards credit: a shopper's own credit page no longer falls back to the shop owner's account when the shopper's login has expired.
* Rewards credit: fixed cases where credit could be spent, returned or earned twice (retrying a failed card payment, cancelling after a refund, a new billing email on a first-order bonus).
* Rewards credit: refunds made before credit is earned now lower the earned amount, and cancelling an order takes back the credit it earned.
* Rewards credit: editing an order so the credit line shrinks now gives the difference back to the customer.
* Rewards credit: typing 0 in the credit box now applies no credit, granted amounts are rounded to the shop's currency, and expiry dates show in the shop's time zone.
* Rewards credit: a rules sync that fails part-way now keeps the old rules and reports an error.
* Rewards credit: ledger rows now carry a revision so Storedash can repair its copy of the ledger.

= 1.35.0 =
* Discounts: sale badges drawn by WooLentor (ShopLentor) product widgets now show the real discount percentage. Before, a product discounted by Storedash could show "0%".

= 1.34.1 =
* Discounts: when a Storedash discount beats a product that is already on sale, the crossed-out price is now the full price. A 20% discount shows full price → 20% off, instead of looking like a small discount on top of the sale price.

= 1.34.0 =
* Frequently bought together: the bundle discount now applies in the cart on headless (Storedash storefront) stores. Before, add-ons shown at the bundle price were charged full price.
* Discounts: a bundle discount and a Storedash discount never add up on the same item. The customer gets whichever price is lower.

= 1.33.0 =
* Sitemap: if your store used Yoast or Rank Math before, the old sitemap address (/sitemap_index.xml) now shows your Storedash sitemap, so Google keeps finding it without you having to resubmit anything. Old Yoast, Rank Math and SEOPress sitemap links now forward to /sitemap.xml instead of showing "page not found".
* Sitemap: opening the sitemap in a browser now shows a clean, readable list ("Generated by Storedash") instead of raw code. Search engines read it exactly as before.

= 1.32.0 =
* Variation photos: when you add or change a variation in WooCommerce, Storedash now receives its main photo and photo gallery right away, so editing that variation in Storedash keeps all of its gallery photos.
* Updates: the plugin now checks for new versions every hour, so new releases show up within about an hour instead of up to 12 hours.

= 1.31.0 =
* Back-in-stock form: the marketing checkbox now follows the shopper's choice. Email → joins your e-mail list, SMS → gives SMS marketing consent, Both → both. The wording changes with the choice ("Email me…", "Text me…", "Email and text me…") and can be customised from Storedash.

= 1.30.0 =
* Back-in-stock form: shoppers can choose to be told by Email, SMS or Both (off by default). Turn it on in Storedash under Settings › SMS › Back in stock. You choose which option the form starts on. Picking SMS or Both shows the phone field and makes it required. SMS-only signups can leave out their email address.
* Signing up again for the same product now updates how the shopper wants to be told (and their phone number) instead of being ignored.

= 1.29.0 =
* Checkout funnel counter (off by default): counts cart, checkout and order sessions per day and sends hourly totals to Storedash. No personal data.
* New: SMS consent checkbox at checkout (off by default), separate from the e-mail one. Turn it on in Storedash under Settings > Cart recovery. Works with the classic and the block checkout; the customer's choice and the exact wording they agreed to are saved on the order and sent to Storedash for SMS campaigns.
* Free-shipping progress bar (off by default) on cart and checkout: 'Add X more for free shipping'.
* Estimated delivery dates under shipping methods (off by default), per method with cutoff time, ship days and holidays.

= 1.27.0 =
* New: kennitala field at checkout for DK Plus. Switch it on in Storedash under Settings > DK Plus > Checkout, choose optional or required and where it sits among the billing fields. Shown for Icelandic addresses only, checked for a valid check digit, saved on the order so Storedash can put it on the DK invoice. Works with both the classic and the block checkout. Nothing changes until you save the setting in Storedash.
* The kennitala field steps aside when another plugin (for example a headless storefront) already adds its own kennitala field to the block checkout, so checkout never asks for it twice or refuses an order that has it.
* New for Storedash SEO (only while it is switched on in Storedash): an XML sitemap at /sitemap.xml, redirects you manage from Storedash (including ones copied from Yoast or RankMath), product structured data for Google, robots.txt rules to block or allow AI crawlers, and an optional /llms.txt that describes your store to AI assistants.
* New: with Storedash SEO on, visits from search and AI crawlers are counted and sent to Storedash once an hour, so you can see which bots read your store.

= 1.26.0 =
* New: native SEO. Storedash can now print your store's SEO head tags itself: page title, meta description, canonical link, robots rules, Open Graph and Twitter cards, product price and availability. Turn it on in Storedash under Settings > Integrations > Storedash SEO. It stays silent while Yoast, RankMath, SEOPress, AIOSEO or The SEO Framework is active, so nothing changes until you choose to switch.
* New: SEO settings, status, bulk meta and migration endpoints for Storedash. The migration copies your existing Yoast / RankMath titles, descriptions and noindex flags into Storedash's own fields; the original plugin's data is left untouched.
* Fixed: discounts with a start or end date are no longer flipped on or off by a scheduled task. Start and end dates are now applied at pricing time, so a discount you paused before its start date stays paused.

= 1.25.0 =
* New: "Buy X get Y" discounts can now pick the cheapest items in the cart ("3 for 2" across products). Set the rule's mode to "cheapest in cart" in Storedash: every qualifying item counts together, and for each full set the cheapest units are discounted (free at 100%). The shopper's own lines are priced down; no extra lines are added. Works with the whole store, chosen products, or whole categories / tags / brands.
* New: "Buy X get Y" discounts can target whole categories, tags and brands (same as bulk discounts).
* The cart and checkout show the real unit price plus "1 free" (or "1 × 50% off") on the discounted line; the Store API exposes `price_discount.kind = bogo_cheapest`, `free_units` and `discount_percent` for headless storefronts.
* All existing rule settings apply to the new mode: quantity / cart-total requirements, "skip products already on sale", sale-vs-regular price basis, "don't combine with coupon codes", "override lower-priority discounts", priority, exclusions and schedule.
* Existing "Buy X get Y" rules keep working exactly as before (extra units of the same product added free).

= 1.24.1 =
* Security: WooCommerce API keys are now accepted only on Storedash endpoints. The plugin decided "is this a Storedash request?" from the whole request URL, query string included, so a key holder could reach any WordPress REST endpoint (for example create users or install plugins) by adding `?x=/wp-json/storedash/` to the URL. The route is now resolved the way WordPress resolves it, and a second check refuses key-authenticated requests that leave the `storedash/` and `woodash/` namespaces.
* Security: storefront customer tokens are scoped the same way (Store API and the customer's own credit balance only).
* Security: registering a storefront account no longer attaches past guest orders placed with the same (unverified) email address. Matches WooCommerce's own My Account registration; past orders stay private until the email is verified.

= 1.24.0 =
* New: gift cards. Tick "Gift card" on a simple or variable product and every unit sold becomes its own gift card code, worth the price paid. Codes are issued when the order is paid and emailed by Storedash to the recipient (or the buyer), on a chosen date if one was picked. Gift cards never expire.
* Shoppers can add a recipient email, name, message and send date on the product page, and redeem codes at checkout (classic checkout, Cart/Checkout blocks and headless storefronts). A card pays as much of the order as it can, including shipping; whatever is left stays on the card.
* Gift card products are not taxed at sale (VAT is charged when the card is used), are always virtual, and cannot be discounted with coupons, Storedash discounts or rewards credit. Gift cards cannot be used to buy gift cards.
* Cancelled or failed orders give the card money back, refunds return the card part to the card, and refunding a gift card purchase takes the value off its cards.
* Storedash can list gift cards, issue them by hand, adjust balances, disable or re-enable cards and resend the email.
* Change: rewards credit is never earned on shipping or fees. The "Order total" earn basis is gone; stores that used it now earn on the subtotal incl. VAT.
* Fix: rewards credit now takes exactly the credit amount off the order. Before, in stores with tax enabled, WooCommerce also took the VAT on that amount off, so the order total and VAT were lower than they should be. VAT is now always charged on the full order value.
* Fix: when rewards credit is set to cover shipping, it now includes shipping from the first time the cart is shown.

= 1.23.2 =
* Headless storefront checkouts no longer create a second copy of the cart when a customer cancels or retries payment, so they get one abandoned-cart reminder instead of two (and none after paying on a retry).

= 1.23.1 =
* Headless storefront checkouts no longer leave a duplicate copy of the ordered cart behind, so customers who complete their order are not later treated as having abandoned a cart.

= 1.23.0 =
* Headless storefronts can now restore abandoned carts from a recovery link, including any saved coupons.
* Abandoned-cart tracking now works on headless storefront checkouts, and a new cart is tracked correctly after an order is placed.
* Storedash can now reorder products in your shop without re-saving them, the same way WooCommerce's own sorting screen does.
* The back-in-stock widget now safely escapes its text in the Elementor editor preview.
* Chat add-to-cart now uses the option the shopper picked in the chat (for example a size or mount) when a variation allows "any" value, instead of failing when that attribute has several values and no default.

= 1.22.0 =
* Headless storefronts can now show quantity discounts to shoppers. The product data includes the quantity offer a product belongs to (its tiers, whether products mix and match, and the shop's own short texts), and the cart says how many qualifying items it holds, which tier it has reached and what the next tier is.
* Discounted cart lines now report which tier they got, so the storefront can label them (for example "−15%").

= 1.21.0 =
* Quantity discounts can now target whole categories, tags and brands, not only hand-picked products. A product qualifies when it is a listed product or sits in a listed category (or one of its subcategories), tag or brand.
* Quantity discounts can now be set to "mix and match": every qualifying product in the cart counts together toward the tier, so one each of three different products reaches the "buy 3" tier. Discounts not set to mix and match keep counting each product on its own, as before.

= 1.20.1 =
* Live chat "add to cart" now works for product variations set to "Any" for an attribute (for example "Any size"). WooCommerce refuses such a variation unless the chosen value is sent along, so the cart request failed. The plugin now sends the product's default value for that attribute, or its only value. When the attribute has several values and no default, the chat reports that the item could not be added and points the customer to the product page instead of picking a value for them.
* When the same add-to-cart is confirmed twice within a few seconds, the second request is still skipped, but the chat now shows the result of the first one instead of showing nothing.

= 1.20.0 =
* Variation photo galleries now show in Storedash. WooCommerce returns a variation's extra gallery photos as attachment IDs only, so the plugin adds a `gallery_images` list (id, address, name, alt text and a small thumbnail) next to `gallery_image_ids` on variation REST responses and webhooks. Nothing WooCommerce returns is changed.

= 1.19.0 =
* The plugin now updates itself from the WordPress Plugins screen. When a new release is published, every site running the plugin shows "Update available" within about 12 hours (or immediately after Dashboard → Updates → "Check again") and installs it with the standard one-click "Update now" link; the WordPress auto-update toggle also works. Updates are fetched from the public release feed at github.com/hafsteinnvidar/storedash-wp-helper, and each downloaded package is checked against the SHA-256 published with the release before it is installed. Sites on 1.18.0 or earlier need one last manual upload to receive this.

= 1.18.0 =
* YouTube and Vimeo videos added to a product description or short description in Storedash now show on the product page. WooCommerce removed every embedded video frame when a product was saved through its REST API, so the video arrived in WordPress as an empty box. The plugin now keeps video frames whose address is an https YouTube (youtube.com, youtube-nocookie.com) or Vimeo (player.vimeo.com) player link, and still removes every other frame. Also applies to variation descriptions. Nothing else in the description is changed.

= 1.17.0 =
* New Rewards credit module. Customers earn store credit on completed (or processing) orders according to rules pushed from Storedash (`POST /wp-json/storedash/v1/credit/sync`), and spend it at checkout as a non-taxable "Rewards credit" line on the classic checkout, the Cart/Checkout Blocks (a "Use my rewards credit" checkbox) and headless storefronts (Store API `extensions.storedash_credit` plus a `storedash_credit` cart update callback). Balances live in a new ledger table in WordPress, are consumed oldest-expiry-first inside a locked transaction, are released when an order is cancelled or fails, and are clawed back or returned as credit on refunds. New authenticated endpoints `GET /credit/balance`, `GET /credit/ledger`, `POST /credit/grant`, `POST /credit/adjust`, and a customer-token `GET /credit/me`. Every ledger movement is sent to Storedash as a signed `credit.*` webhook. A daily `storedash_credit_expire` cron records expired credit.
* Marketing consent given through the back-in-stock waitlist form and the product enquiry form is now reported to Storedash with its own source (`waitlist_optin` / `enquiry_optin`) instead of being labelled as the newsletter signup widget. Merchants can therefore target a welcome automation or a list at real newsletter signups only. Existing subscribers keep their recorded source; no data is changed.

= 1.16.0 =
* Bulk product edits made in Storedash are now written to the store through a new authenticated `POST /wp-json/storedash/v1/products/bulk` endpoint. Each product or variation is saved through WooCommerce's own REST update logic, so validation, stock and price lookup tables, and plugin hooks behave exactly as with the standard API. The endpoint works within a time budget and reports which items it did not reach, so large edits on slower hosting complete in several short requests instead of failing with a timeout. Stores on an older plugin version keep using the standard WooCommerce batch endpoint.

= 1.15.0 =
* Shipment tracking written by Storedash can now carry a carrier tracking link. The `POST /wp-json/storedash/v1/orders/{id}/shipment-tracking` endpoint accepts an optional `custom_tracking_link`; when present, the WooCommerce Shipment Tracking extension records the carrier as a custom provider with that link (so Icelandic carriers such as Dropp and Pósturinn get a clickable link in order emails and the account page). Without the link, behaviour is unchanged. Stores without the extension additionally get a `_tracking_link` order meta.

= 1.14.0 =
* Headless storefronts can now add shoppers to the back-in-stock waitlist through a new authenticated `POST /wp-json/storedash/v1/waitlist/entries` endpoint. Entries land in the same table as the on-site widget, so restock notifications, the dashboard waitlist, and conversion tracking all work unchanged. Rate-limited per shopper and per email.

= 1.10.0 =
* Storedash can now discover the store's own order and product statuses, including custom ones added by other plugins, through a new read-only `/wp-json/storedash/v1/statuses` endpoint. Previously the dashboard assumed the WooCommerce core status list, so orders and products parked in a custom status were unlabelled or missing.
* Listing products by a custom product status through the WooCommerce REST API now works. WooCommerce validates `status`, `include_status` and `exclude_status` against a fixed list and rejected custom statuses with a 400 error; those lists now also include the statuses registered on your store. Requests that use only the standard statuses behave exactly as before.

= 1.9.2 =
* Marketing consent given on waitlist and enquiry forms now reaches the marketing list. A wrong internal class name meant the consent checkbox on those forms was silently ignored; checkout and signup-widget consent were unaffected.
* Cart recovery works again after a shopper clicks a recovery link and then abandons a second time. Previously that cart was permanently excluded from further recovery emails.
* WooCommerce Blocks carts and headless storefronts now see discount names, badges, and savings for store-wide, product, category, tag, and brand discounts. Prices were already correct; the discount metadata was missing.
* The bulk-pricing table on product pages now respects the "skip products already on sale" option, matching what the cart actually charges.
* Repeated shipment-tracking writes with the same tracking number and carrier no longer create duplicate tracking entries.
* Clean uninstall now also removes the customer-tokens table, and deactivation clears its purge task.
* Removed an unused internal recovery endpoint and assorted dead code.

= 1.9.1 =
* Category discounts now also apply to products filed only under a subcategory of the targeted category, matching what a category archive shows. Previously a discount on a parent category reached only products explicitly assigned to that parent, so items sitting in a child category alone appeared on the category page at full price. Tag targeting is unaffected (tags are not hierarchical), and product exclusions and the "skip products already on sale" option continue to take precedence.
* Headless storefronts now see discounted catalog prices. The Store API (`wc/store/v1/products`) previously reported stored prices, so a store built on it showed every discounted product at full price even though the discount was applied correctly at checkout. Product responses now carry the discounted `prices.price` and report `on_sale`, so storefronts render the reduced price with the original struck through. Cart and checkout pricing is unchanged, and the WooCommerce admin REST API (`wc/v3`) is deliberately untouched so exports, integrations and syncs keep seeing the merchant's own prices.
* Discounted variable products now show the discount badge. A variable product has no price of its own — its variations carry the prices — so the badge check came back empty and only the struck-through price range appeared, leaving variable and simple products looking inconsistent on the same shelf. The badge now reflects the discount on the cheapest variation, which is the price the listing leads with.

= 1.7.2 =
* Headless stores: customer-facing account links in WordPress and WooCommerce emails (password reset and similar) now point at the headless storefront instead of wp-login.php and the WooCommerce My Account page, so a shopper who requests a reset from the storefront is no longer sent to a dead end on the WordPress origin. Inactive unless the storedash_storefront_url option is set, so non-headless stores are unaffected.

= 1.7.1 =
* Email Signup widget: added a "Preview in Editor" switch under Privacy & Messages that renders the success or error message inside the Elementor preview. The message only appears on the frontend after a submission, so its colours, typography, padding and radius previously had to be styled blind. The setting affects the editor only and never renders on the live page.

= 1.7.0 =
* Email Signup Elementor widget: rebuilt the Style tab. The single section of six colour pickers is replaced by Layout, Form Box, Heading, Description, Input Field, Button, and Privacy & Messages sections, adding typography (font family, size, weight, spacing) for every text element, border and border-radius controls for the form, input and button, padding, box shadows, normal/hover button states, hover animation and transition duration.
* Email Signup widget: the button can now be positioned to the right of, left of, below or above the email field, with controls for the gap, field alignment and the width at which the button wraps onto its own line.
* Email Signup widget: per-element text alignment for the heading, description, input, button, privacy notice and messages, plus a widget-wide alignment default. All layout, spacing and alignment controls are responsive per device.
* Email Signup widget: fixed the button dropping onto its own line below the email field instead of sitting beside it. Themes that style form fields with `width: 100%` (most of them) made the field claim the whole row; the field's width is now reset so "Right of Field" and "Left of Field" keep the button inline until the column is genuinely too narrow for it.
* No changes to saved settings: existing Email Signup widgets keep their configured colours and appearance.

= 1.6.1 =
* Fixed a fatal memory-exhaustion error (HTTP 500 on every storedash/v1 endpoint) on sites where a third-party capability filter calls wp_get_current_user() — e.g. Yoast SEO. The REST key authentication no longer performs capability checks inside the determine_current_user filter (capabilities are enforced by each route's permission callback, matching WooCommerce core), and the filter is now guarded against re-entrant calls.

= 1.6.0 =
* Removed the custom Taxonomies module (storedash/v1/brands and product-brands endpoints). Storedash and its sync now use WooCommerce's native brands support (WC 9.6+). On stores running WC below 9.6 the product_brand taxonomy is unregistered until WooCommerce is updated.

= 1.4.0 =
* Added GET /storedash/v1/payment-gateways returning every configured payment gateway (enabled and disabled) with its refund-support capability, so Storedash can tell which providers allow automatic refunds.
* Added GET /storedash/v1/orders/{id}/payment-meta resolving an order's gateway, refund support, transaction id and provider transaction URL, including orders whose gateway is no longer installed.

= 1.3.1 =
* Throttle cart.updated webhooks (leading+trailing, default 120s window) to prevent webhook bursts during checkout.

= 1.3.0 =
* Discount engine overhaul: display discounts (store-wide/product/category/tag/brand) now apply to actual cart and checkout prices, not just displayed prices.
* Deterministic discount resolution: priority, then biggest customer saving, then oldest rule. One discount per product/cart line.
* New per-rule "apply to sale price" setting controlling whether a discount stacks on merchant sale prices.
* Discounts with cart conditions no longer alter catalog price display (advertised prices are always honored).
* UTC-consistent discount scheduling; unused tracking table removed.
* Privacy: shopper carts are no longer captured at all until the store is connected to a Storedash account, and no cart, waitlist, enquiry or opt-in data is sent off-site before then; clearing a webhook URL option now disables that call.
* Settings: cart tracking, marketing opt-in, abandonment time and retention days are now managed centrally from the Storedash dashboard; the plugin's Settings screen keeps the local Clean Uninstall switch.
* Waitlist: back-in-stock notifications mark entries as notified, so shoppers are no longer re-notified on every restock.
* Security: hardened the media upload-from-url endpoint against SSRF, enforced the API key read/write scope, stopped an unauthenticated header from suppressing outbound webhooks, and stopped exposing the webhook secret in the admin page source.
* Admin: refreshed the plugin admin interface with collapsible diagnostics sections and the bundled OFL-licensed Inter font.
* Fixes: Posturinn auto-shipments only skipped for Storedash-managed orders, schema upgrades now apply on update, complete data removal on uninstall, and the live-chat widget is now properly enqueued.
* Housekeeping: removed dead code, corrected PSR-4 autoloading for case-sensitive hosts, regenerated the translation template, and cleaned the code to pass phpcs with zero errors and warnings.

= 1.2.6 =
* Marketing opt-in consent sources. Customers can now grant marketing consent from the store, feeding the Storedash opt-in subscriber list:
    * Classic checkout: an optional "receive promotional emails" checkbox on the order-review step.
    * Block (Store API) checkout: the same opt-in via the WooCommerce Additional Checkout Fields API (requires WooCommerce 8.9+).
    * Elementor "Email Signup" widget: a standalone single-opt-in email-capture form placeable on any page.
* On consent, the plugin posts a signed `subscription.optin` webhook to Storedash (reusing the existing X-WooDash-Signature envelope). Checkbox rendering is controlled remotely from the Storedash app (Carts settings), and each source is idempotent.

= 1.2.4 =
* Added POST /storedash/v1/coupons/{id}/status endpoint to set a coupon's publish/draft status — the one coupon operation the WooCommerce REST API cannot perform. All other coupon CRUD continues to use the standard WooCommerce REST API.

= 1.2.3 =
* Added the required "External services" disclosure to readme.txt for WordPress.org compliance.
* Corrected the readme Stable tag to match the plugin version.
* Output-escaping and input-sanitization hardening across admin, webhook-notice and discount-display output.

= 1.1.0 =
* Improved security: escaped all translatable output strings
* Fixed text domain consistency across all translation calls
* Added WooCommerce Blocks compatibility declaration
* Improved nonce verification in AJAX handlers
* Migrated all logging to use centralized debug logger
* Added readme.txt and LICENSE file
* Added translation template (.pot) support

= 1.0.1 =
* Initial public release

== Upgrade Notice ==

= 1.19.0 =
Adds one-click updates from the Plugins screen. This is the last version that has to be uploaded by hand.

= 1.4.0 =
Adds payment-gateway capability endpoints so Storedash can detect which providers support automatic refunds and link out to provider transactions. Recommended update for all users.

= 1.3.1 =
Throttles cart update webhooks during checkout to prevent bursts of 10-15 webhooks per session. Recommended update for all users.

= 1.3.0 =
Important fix: catalog discounts now apply at checkout (not just on display), and shopper data is neither captured nor sent off-site until the store is connected. Recommended update for all users.

= 1.2.6 =
Adds marketing opt-in consent capture (checkout checkbox for classic and block checkout, plus an Elementor email-signup widget). Recommended update for all users.

= 1.2.4 =
Adds a coupon publish/draft status endpoint. Recommended update for all users.

= 1.2.3 =
Adds the required external-services disclosure and additional output/input hardening. Recommended update for all users.

= 1.1.0 =
Security and compatibility improvements. Recommended update for all users.
