<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Loads the Free AI lane classes (issues #35, #36, #39, #40, #41). Every class here works without
 * consent, a connector or a key. Hosted calls only happen after consent and through the connector filter.
 */
require_once __DIR__ . '/class-tzsem-ai-free-core.php';
require_once __DIR__ . '/class-tzsem-ai-knowledge-builder.php';
require_once __DIR__ . '/class-tzsem-ai-gap-detection.php';
require_once __DIR__ . '/class-tzsem-ai-gap-page.php';
require_once __DIR__ . '/class-tzsem-ai-faq-suggestions.php';
require_once __DIR__ . '/class-tzsem-ai-setup-check.php';
require_once __DIR__ . '/class-tzsem-ai-monthly-insights.php';
// Basic multilingual replies (#26): locale rules, reviewed fixed texts and consent-gated hosted translation.
require_once __DIR__ . '/ai-assist/class-tzsem-ai-multilingual.php';
require_once __DIR__ . '/class-tzsem-ai-answer-box.php';
TZSEM_Ai_Gap_Detection::register();
TZSEM_Ai_Gap_Page::register();
TZSEM_Ai_Faq_Suggestions::register();
// Any publish, unpublish or edit of a FAQ entry drops the cached public answers (#39 -> #20 cache).
add_action( TZSEM_Ai_Knowledge_Builder::CHANGED_ACTION, array( 'TZSEM_AI_Answer_Box', 'invalidate' ) );
