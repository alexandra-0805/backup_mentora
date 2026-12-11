<?php

// GET api/v1/chat.php?q=How+do+I+apply: the Mentora Brain chatbot (the chat widget on the home page).
// Public: anyone may ask. It answers only from ai/brain/knowledge.php (public information), never reads the
// database or any account, and saves nothing, so questions aren't stored.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';
require_once __DIR__ . '/../../ai/brain/chat.php';

mentora_api_get_only();
set_exception_handler(static function (Throwable $exception): void {
    error_log('Mentora chat: ' . $exception->getMessage());
    mentora_api_error(500, 'server_error', 'Something went wrong. Please try again later.');
});

$question = $_GET['q'] ?? null;
if (!is_string($question) || trim($question) === '' || mb_strlen($question) > MENTORA_CHAT_MAX_QUESTION) {
    mentora_api_error(400, 'bad_question', 'q must be a question of 1 to ' . MENTORA_CHAT_MAX_QUESTION . ' characters.');
}

mentora_api_data(mentora_brain_chat_answer($question));
