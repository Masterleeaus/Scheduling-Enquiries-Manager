# Founder's Covenant in the plugin (issue #701)

**Where:** Scheduling & Enquiries > Help, last section "About", linked from the Help contents list as
"About and Founder's Covenant". It sits outside the searchable help items, so the search box never hides it. No
login beyond the Help screen's own capability, no paywall, no onboarding step, no notice elsewhere.

**What it shows:** a short About paragraph naming Titan Zero's shared product principles (truth, humanity, hope,
individual sovereignty, collective participation, accessibility, financial and operational sustainability; purpose
ahead of profit maximisation), then the covenant, version 1 approved 2026-12-25, attributed to "the founder of Titan
Zero" with no other personal details, and a line saying it is a personal declaration, not terms of use, and that
nobody is asked to agree with it.

**How it is kept exact:** the text lives in `includes/class-tzsem-founder-covenant.php` and is bundled with the
plugin; nothing is loaded from outside. The covenant paragraphs are not run through translation, so they always
read as approved; the surrounding headings and notes are translatable. `tests/unit/founder-covenant-test.php`
fails if any word changes, and checks the section has no form, field, button, script, image, outside link or upsell
wording.

**Changing it:** a new approved version replaces `lines()`, bumps `VERSION` and `APPROVED`, and updates the test's
copy in the same PR. Corrections or suggestions go to support@titanzero.io, which the section names.

**Sustainability review:** the section adds one small PHP file and no database, option, request, script or
style. It does not affect any free feature, AI control or WordPress.org directory rule on advertising.
