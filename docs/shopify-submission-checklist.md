# GrowShopHigh Shopify submission checklist

Updated: 2026-08-11

This checklist separates repository work from production and Partner Dashboard actions. Do not submit until every release-blocking item is verified against the live app.

## Release blockers outside the repository

- [ ] Deploy the current application and static marketing-site changes.
- [ ] Make `https://app.growshophigh.com/api/health/ready` return HTTP 200. A 503 means a required worker, scheduler, mail, database, or configured dependency is unhealthy.
- [ ] Set production `SHOPIFY_PUBLIC_APP_SCOPES=read_products,write_products,read_content,write_content`. The current live authorization request was observed requesting unrelated locale, location, product-feed, product-listing, and online-store-page scopes.
- [ ] Run `shopify app deploy` from this repository so `shopify.app.toml` scopes, redirect URLs, and webhook subscriptions reach the linked production app.
- [ ] Decide whether to keep the supported legacy OAuth flow for this release or migrate to Shopify managed installation. The current TOML explicitly preserves legacy OAuth because the application implements authorization-code callbacks.
- [ ] Set `APP_ENV=production`, `APP_DEBUG=false`, `SHOPIFY_BILLING_TEST_MODE=false`, real transactional mail, queue workers, and scheduler.
- [ ] Verify `support@growshophigh.com` and `legal@growshophigh.com` receive mail and are monitored.
- [ ] Publish the marketing site so Privacy, Terms, Support, and Data Requests links return HTTP 200. The previously inspected live marketing site had placeholder or missing links.
- [ ] Ensure prices, trial length, limits, and feature availability match the active database plan catalog and Shopify listing exactly.

## Install and embedded-app review

- [ ] Install only from the Shopify-generated install link on a clean development store.
- [ ] Confirm install begins immediately, asks only for the four declared scopes, and completes without a manual API-key form.
- [ ] Confirm session-token authenticated navigation works inside Shopify admin, including refresh and a second staff browser session.
- [ ] Test uninstall, reinstall, expired/revoked token recovery, and opening the wrong store in another browser tab.
- [ ] Confirm every primary route is free of 4xx/5xx responses, blank screens, clipped content, and broken back navigation.
- [ ] Verify App Bridge and embedded navigation in current Chrome, Safari, and mobile-sized layouts.

## Data synchronization and privacy

- [ ] Test stores with 0, 1, 50, 250, and more than 250 products; repeat for collections, pages, and blogs.
- [ ] Verify pagination, product-to-collection relationships, Shopify collection product counts, and deletion of stale products, collections, pages, and blogs.
- [ ] Verify custom-domain links use Shopify's primary domain while Admin API calls continue using the permanent myshopify.com domain.
- [ ] Send signed test webhooks for `app/uninstalled`, `app_subscriptions/update`, `customers/data_request`, `customers/redact`, and `shop/redact`.
- [ ] Confirm webhook HMAC rejection, idempotency, retry behavior, redaction, credential revocation, and operational-log pruning.
- [ ] Confirm the app requests no protected customer-data scopes and stores no Shopify customer records.

## Billing and plan accuracy

- [ ] Test the 14-day trial and live recurring charges through Shopify Billing API.
- [ ] Test approval, decline, return, duplicate callback, upgrade, downgrade, cancellation, uninstall, and reinstall.
- [ ] Verify Starter is $19/month with 600 credits, 20 product drafts, 5 collection drafts, 8 topics, 1 blog, 1 audit, and 1 readiness report per month.
- [ ] Verify Growth is $39/month with 1,600 credits, 60 product drafts, 15 collection drafts, 30 topics, 4 blogs, 3 audits, 4 readiness reports, and 25 tracked keywords per month.
- [ ] Confirm usage counters reset at the expected billing boundary and explain credit expiry before purchase.

## Merchant accuracy and usability

- [ ] Require a successful, current Shopify sync before presenting a report as current.
- [ ] Confirm all catalog counts use the full synced dataset; only display lists are sampled.
- [ ] Confirm PageSpeed values identify Google PageSpeed Insights, strategy, URL, and measurement time.
- [ ] Confirm store-audit and AI-answer scores display methodology version, generation time, Shopify sync time, data status, and limitations.
- [ ] Never label heuristic readiness as an official ChatGPT, Gemini, Claude, Perplexity, Google, or Shopify score.
- [ ] Manually validate recommendations: every recommendation must cite an observed gap, identify the affected page/entity, and suggest a feasible merchant action.
- [ ] Confirm AI-generated text is editable and clearly asks for merchant review before publishing.
- [ ] Test plain-language empty, loading, stale, partial-data, provider-error, and success states with a non-technical merchant.

## App listing and reviewer package

- [ ] Upload `public/images/growshophigh-app-icon.png` as the 1200 x 1200 app icon.
- [ ] Capture unique screenshots of the real UI without browser chrome, test data, personal information, pricing text, or unsupported claims.
- [ ] State that the Online Store channel is required for storefront-content features.
- [ ] Use only features available to reviewers and describe AEO/GEO as evidence-based content readiness.
- [ ] Add accurate pricing details only in Shopify's designated pricing fields.
- [ ] Provide a short screencast covering install, sync, audit, readiness report, generation, review, publish, billing, and uninstall.
- [ ] Provide review credentials only if the review flow genuinely requires them; include exact steps and any feature flags.
- [ ] Add API contact and emergency developer contact email and phone in Partner Dashboard.
- [ ] Complete Shopify's automated app checks and resolve every warning before submission.

## Final release gate

Release only when the full automated suite, production build, Composer audit, npm audit, live readiness check, clean-store install, billing test, webhook test, and accuracy sample all pass on the same deployed revision.
