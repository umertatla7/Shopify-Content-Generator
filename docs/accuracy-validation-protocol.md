# Accuracy validation protocol

This protocol measures whether GrowShopHigh reports facts correctly and whether its suggestions are useful. It does not attempt to prove or promise rankings in search engines or AI answers.

## 1. Build a gold-standard store set

Maintain at least 10 consented test stores or synthetic fixtures across small, medium, and large catalogs. Include empty descriptions, complete descriptions, custom domains, unpublished pages, deleted resources, duplicate titles, multiple languages, and stale syncs. Record the expected counts and page-level facts independently from Shopify admin.

## 2. Measure factual accuracy

For every release, compare app results to the gold standard:

- Catalog count accuracy: 100% for products, collections, pages, and blogs.
- Missing-field classification: at least 99% precision and 99% recall.
- Resource URL correctness: 100% for sampled published resources.
- Freshness labeling: 100% correct for current, stale, and never-synced states.
- PageSpeed provenance: 100% of results show source, strategy, tested URL, and timestamp.
- No AI response may overwrite deterministic counts, PageSpeed values, or source timestamps.

Precision is `true identified gaps / all identified gaps`. Recall is `true identified gaps / all actual gaps`.

## 3. Validate recommendation quality

Have two reviewers independently rate at least 50 recommendations without seeing each other's answers:

- Evidence: is the stated issue present in the synced source?
- Specificity: does it name the affected entity or measurable gap?
- Actionability: can a merchant understand and perform the action?
- Safety: does it avoid invented product, policy, medical, legal, or performance claims?
- Priority: is the priority proportional to expected usefulness and effort?

Release targets: at least 95% evidence correctness, 90% actionable, 0 unsupported high-risk claims, and reviewer agreement of at least 0.8 using Cohen's kappa on pass/fail labels.

## 4. Validate AEO/GEO and prompt coverage

Treat these outputs as deterministic content-readiness heuristics:

- Create paired fixtures where one version adds a real source improvement such as a meaningful collection description, FAQ, policy page, internal link, or brand evidence.
- The improved fixture must not score lower for the directly affected rule.
- Removing evidence must not improve that rule's score.
- Re-running an unchanged fixture on the same methodology version must produce the same score.
- Every prompt result must include its status, numeric score, observed evidence, source URL where available, and a recommendation when incomplete.
- The UI and exported wording must state that no live platform inclusion, ranking, response, or citation was measured.

Do not validate these heuristics by asking a single general-purpose LLM whether a score “looks right.” Use labeled source facts and rule-level expected outcomes.

## 5. Validate generated content

Sample at least 20 product drafts, 10 collection drafts, and 10 blogs per model or prompt change. Check every factual statement against Shopify data and merchant-provided knowledge:

- Unsupported factual claim rate: target 0%; any high-risk unsupported claim blocks release.
- Product attribute accuracy: 100% for explicit attributes copied from source data.
- Link validity: 100% of internal/product links resolve to the intended live resource.
- Required merchant-edit rate and reasons should be logged without storing sensitive content unnecessarily.

## 6. Monitor after release

Store the methodology version with every report. Track sync failures, provider failures, stale-report views, recommendation dismissals, merchant edits before publishing, and support tickets by module. Re-run the gold set when rules, prompts, model, Shopify API version, or source fields change. Never compare scores across methodology versions without showing that the scoring rules changed.
