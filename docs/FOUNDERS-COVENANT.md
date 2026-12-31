# Founder's covenant and product principles (issue #701)

## Where it is

Scheduling & Enquiries > Help, at the foot of the screen: **About: founder's covenant and product principles**. It opens the hidden screen `admin.php?page=tzsem-about` (`TZSEM_About_Page`), which needs the same capability as Help (`tz_sem_access`). It is not in the menu, not part of setup or onboarding, and nothing on any screen sends people to it except that one link.

## What it shows

1. **Founder's covenant:** the founder's personal declaration, exactly as approved in #701, shown as a quotation in English with its version line (`TZSEM_About_Page::VERSION`). A note above it says that using the plugin does not mean agreeing with it or endorsing it, and that there is nothing to accept. It names no person and holds no biographical details.
2. **Product principles:** truth, humanity, hope, sovereignty, collective participation, accessibility and sustainability, with purpose ahead of making the most money. These are how the product is built and run, kept in their own section so they are not read as part of the personal declaration.
3. **Corrections and suggestions:** a link to the plugin's public issue tracker.

## Rules for changing it

- The covenant text is untranslated on purpose: a translation would be a different text. The headings, the note and the principles are translatable.
- Change the covenant only with a new founder-approved version: update `TZSEM_About_Page::covenant()`, `VERSION` and the approved text in `tests/unit/founders-covenant-test.php` together. The test fails on any other change, down to a single character.
- No form, tick box, consent, tracking, advertising, upsell or remote content on this screen. The test checks for each.

## Sustainability and directory review

- **Offline and private:** the text is bundled in the plugin. The screen loads nothing from elsewhere, stores nothing and sends nothing; the only outside link is the issue tracker, opened by the reader.
- **WordPress.org directory rules:** no forced agreement, no advertising, no upsell and no change to how the plugin works. The screen is reachable only from a low-prominence link on Help.
- **Cost:** one small PHP file and one link; no database table, option, scheduled task or external service.
- **Accessibility:** one main heading, three labelled sections, the covenant as a `blockquote` marked `lang="en"`, and a link that says it opens a new tab.

## Not decided here

The version line reads "Version 1, 25 December 2026", the date the covenant was posted on #701. If the founder wants a different version label or a named attribution, change `VERSION` and the note together.
