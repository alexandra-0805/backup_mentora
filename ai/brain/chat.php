<?php

/**
 * Mentora Brain, part 5: the chatbot. Answers visitors' questions about Mentora from ai/brain/knowledge.php.
 *
 * The brain's "chat" task learns which topic a question is about from each topic's example questions
 * (the same Naive Bayes model as the other tasks), then the bot replies with that topic's written answer.
 * It never makes answers up: when no topic is a confident match, or a topic's company fact is still empty,
 * it says so and points to hello@mentora.ph.
 */

declare(strict_types=1);

require_once __DIR__ . '/data.php';

/** At or above this the bot answers. */
const MENTORA_CHAT_MIN_CONFIDENCE = 0.45;
/** It also answers from this confidence when the top topic is this many times likelier than the next one. */
const MENTORA_CHAT_CLEAR_CONFIDENCE = 0.25;
const MENTORA_CHAT_CLEAR_LEAD = 3.0;
/** Below an answer but from here, it asks "Did you mean…?" with the likeliest topics. */
const MENTORA_CHAT_MAYBE_CONFIDENCE = 0.12;
const MENTORA_CHAT_MAX_QUESTION = 300;

/** Filler words that say nothing about the topic. (Question words like who/when/how are kept: they help.) */
const MENTORA_CHAT_STOPWORDS = [
    'a', 'an', 'the', 'is', 'are', 'was', 'were', 'be', 'am', 'of', 'to', 'in', 'on', 'for', 'and', 'or', 'it', 'its',
    'i', 'me', 'my', 'you', 'your', 'we', 'our', 'us', 'do', 'does', 'did', 'can', 'could', 'would', 'should', 'will',
    'please', 'pls', 'plz', 'po', 'ba', 'ang', 'ng', 'mga', 'yung', 'lang', 'naman', 'this', 'that', 'there', 'here', 'any',
    'some', 'just', 'tell', 'know', 'want', 'like', 'about', 'with', 'at', 'by', 'so', 'if', 'then', 'also', 'as',
    'get', 'what', 'whats', 'im', 'ive', 'ill', 'id', 'kayo', 'ka', 'ko', 'ikaw', 'sa', 'na', 'pa', 'um', 'uh', 'ah',
    'have', 'has', 'really', 'very', 'much', 'too', 'still', 'now', 'right', 'may', 'meron', 'kung', 'pag',
];

/** Phrases read as one word before the words are split. */
const MENTORA_CHAT_PHRASES = [
    "what's up" => ' hi ', 'whats up' => ' hi ', 'wassup' => ' hi ', 'sign up' => ' signup ', 'log in' => ' login ',
    'sign in' => ' login ', 'work from home' => ' remote ', 'part time' => ' parttime ', 'full time' => ' fulltime ',
];

/** A question with only these words ("Tell me about Mentora", "the company?") is about Mentora itself. */
const MENTORA_CHAT_ABOUT_WORDS = ['mentora', 'company', 'ph', 'philippines'];

/** Greetings and thanks said before a real question ("hi, how do I apply?") are dropped so the question wins. */
const MENTORA_CHAT_PLEASANTRIES = ['hi', 'good', 'morning', 'afternoon', 'evening', 'day', 'magandang', 'umaga', 'hapon', 'thanks', 'ok', 'sige'];

/** Words that mean the same thing to the bot (also English slang, chat shorthand and Taglish). */
const MENTORA_CHAT_SYNONYMS = [
    'internship' => 'intern', 'interns' => 'intern', 'ojt' => 'intern', 'practicum' => 'intern', 'student' => 'intern', 'students' => 'intern',
    'virtual' => 'va', 'assistant' => 'va', 'vas' => 'va',
    'owner' => 'ceo', 'boss' => 'ceo', 'president' => 'ceo', 'founder' => 'ceo', 'founders' => 'ceo', 'chief' => 'ceo',
    'started' => 'start', 'begin' => 'start', 'began' => 'start', 'founded' => 'founded', 'established' => 'founded',
    'mentors' => 'mentor', 'coach' => 'mentor', 'supervisor' => 'mentor', 'agents' => 'agent',
    'modules' => 'module', 'courses' => 'module', 'lessons' => 'module',
    'paano' => 'how', 'pano' => 'how', 'ano' => 'what', 'sino' => 'who', 'kailan' => 'when', 'saan' => 'where',
    'salamat' => 'thanks', 'thank' => 'thanks', 'ty' => 'thanks', 'thx' => 'thanks', 'tnx' => 'thanks', 'tysm' => 'thanks', 'thankyou' => 'thanks',
    'hello' => 'hi', 'hey' => 'hi', 'hii' => 'hi', 'helo' => 'hi', 'kumusta' => 'hi', 'kamusta' => 'hi', 'yo' => 'hi', 'sup' => 'hi',
    'robot' => 'bot', 'robots' => 'bot', 'chatbot' => 'bot', 'bots' => 'bot', 'automated' => 'bot',
    'okey' => 'ok', 'okie' => 'ok', 'oki' => 'ok', 'okay' => 'ok', 'kk' => 'ok', 'noted' => 'ok', 'alright' => 'ok',
    'hmm' => 'hm', 'hmmm' => 'hm', 'hahaha' => 'haha', 'lol' => 'haha', 'hehe' => 'haha',
    'byee' => 'bye', 'goodbye' => 'bye', 'ingat' => 'bye',
    'tao' => 'human', 'totoo' => 'real', 'someone' => 'person', 'somebody' => 'person',
    'sahod' => 'salary', 'sweldo' => 'salary', 'suweldo' => 'salary', 'pay' => 'salary', 'paid' => 'salary', 'pays' => 'salary',
    'wage' => 'salary', 'wages' => 'salary', 'compensation' => 'salary', 'earn' => 'salary', 'income' => 'salary', 'stipend' => 'salary', 'allowance' => 'salary',
    'magkano' => 'how',
    'vacancy' => 'hiring', 'vacancies' => 'hiring', 'opening' => 'hiring', 'openings' => 'hiring', 'hire' => 'hiring', 'job' => 'hiring', 'jobs' => 'hiring', 'trabaho' => 'hiring',
    'located' => 'location', 'address' => 'location', 'wfh' => 'remote', 'onsite' => 'office',
    'signin' => 'login', 'logon' => 'login', 'cant' => 'cannot', 'pw' => 'password', 'passed' => 'pass', 'register' => 'signup',
    'resume' => 'resume', 'résumé' => 'resume', 'cv' => 'resume',
    'requirement' => 'requirements', 'qualifications' => 'requirements', 'qualification' => 'requirements',
    'u' => 'you', 'r' => 'are', 'ur' => 'your',
];

/** The knowledge file: ['company' => [...], 'topics' => [...]]. */
function mentora_brain_knowledge(): array
{
    static $knowledge = null;

    return $knowledge ??= require __DIR__ . '/knowledge.php';
}

/** Features of a chat question: its words, lowercase, synonyms merged, filler words and plural -s dropped. */
function mentora_brain_chat_features(string $text): array
{
    static $stop = null;
    $stop ??= array_flip(MENTORA_CHAT_STOPWORDS);
    $text = ' ' . preg_replace('/\s+/u', ' ', str_replace(['’', '‘'], "'", mb_strtolower($text))) . ' ';
    foreach (MENTORA_CHAT_PHRASES as $phrase => $word) {
        $text = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $word, $text);
    }
    preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);
    $features = [];
    foreach ($matches[0] as $word) {
        $word = MENTORA_CHAT_SYNONYMS[$word] ?? $word;
        if (isset($stop[$word]) || mb_strlen($word) < 2) {
            continue;
        }
        if (mb_strlen($word) > 4 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
            $word = MENTORA_CHAT_SYNONYMS[mb_substr($word, 0, -1)] ?? mb_substr($word, 0, -1);
        }
        $features[] = $word;
    }

    return $features;
}

/** Training examples of the chat task: each topic's questions, and its title. */
function mentora_brain_chat_examples(): array
{
    $examples = [];
    foreach (mentora_brain_knowledge()['topics'] as $id => $topic) {
        foreach (array_unique([...$topic['questions'], $topic['title'], $topic['ask'] ?? $topic['title']]) as $question) {
            $features = mentora_brain_chat_features($question);
            if ($features) {
                $examples[] = ['label' => (string) $id, 'features' => $features, 'text' => $question, 'source' => 'knowledge', 'ref' => (string) $id];
            }
        }
    }

    return $examples;
}

/**
 * The chat model: the trained one in ai/models, or (if it's missing or older than knowledge.php or this file)
 * one trained now in memory. Training takes a few milliseconds.
 */
function mentora_brain_chat_model(): MentoraBrainModel
{
    static $model = null;
    if ($model !== null) {
        return $model;
    }
    $file = mentora_brain_model_file('chat');
    if (is_file($file) && filemtime($file) >= max(filemtime(__DIR__ . '/knowledge.php'), filemtime(__FILE__))) {
        $model = MentoraBrainModel::load($file);
    }

    return $model ??= MentoraBrainModel::train('chat', mentora_brain_chat_examples());
}

/**
 * Fix small typos: an unknown word of 4+ letters becomes the one known word (or synonym) it's closest to,
 * one letter off (two for words of 8+ letters). Ties and anything further away are left alone.
 */
function mentora_brain_chat_correct(array $features, array $vocabulary): array
{
    $candidates = $vocabulary +array_filter(MENTORA_CHAT_SYNONYMS, static fn(string $to): bool => isset($vocabulary[$to]));
    foreach ($features as $i => $word) {
        $length = strlen($word);
        if (isset($vocabulary[$word]) || $length < 4 || $length > 30 || !preg_match('/^[a-z]+$/', $word)) {
            continue;
        }
        $limit = $length >= 8 ? 2 : 1;
        $best = [];
        foreach ($candidates as $candidate => $to) {
            if (abs(strlen((string) $candidate) - $length) > $limit) {
                continue;
            }
            $distance = levenshtein($word, (string) $candidate);
            if ($distance <= $limit) {
                $best[$distance][] = $to === true ? (string) $candidate : (string) $to;
            }
        }
        if ($best) {
            $closest = array_unique($best[min(array_keys($best))]);
            if (count($closest) === 1) {
                $features[$i] = $closest[0];
            }
        }
    }

    return array_values($features);
}

/** A visitor-style question for a topic ("How do I apply?"), for suggestion buttons. */
function mentora_brain_chat_ask(string $topicId): string
{
    $topic = mentora_brain_knowledge()['topics'][$topicId] ?? null;

    return $topic ? (string) ($topic['ask'] ?? $topic['title']) : '';
}

/**
 * Answer a question: ['topic' => id|null, 'title', 'answer', 'link' => ['label', 'href']|null,
 * 'confidence' => 0-1, 'suggestions' => [questions to try]].
 * In 'answer', a blank line separates chat messages and lines starting with "1. " or "- " are list items.
 *
 * Three kinds of reply, like a real support desk:
 * - sure: the topic's answer;
 * - unsure between a few topics: "Did you mean…?" with those topics as buttons;
 * - no idea: an honest "I didn't catch that", what it can help with, and the team's email.
 */
function mentora_brain_chat_answer(string $question): array
{
    $knowledge = mentora_brain_knowledge();
    $company = $knowledge['company'];
    $email = $company['email'];
    $model = mentora_brain_chat_model();
    $features = $model->knownFeatures(mentora_brain_chat_correct(mentora_brain_chat_features($question), $model->vocabulary));
    $content = array_values(array_diff($features, MENTORA_CHAT_PLEASANTRIES));
    if ($content) {
        $features = $content;
    }
    $guess = $features ? $model->predict($features) : [];
    $ranked = array_keys($guess);
    $topicId = (string) ($ranked[0] ?? '');
    $confidence = $guess ? (float) $guess[$topicId] : 0.0;
    $runnerUp = isset($ranked[1]) ? (float) $guess[$ranked[1]] : 0.0;
    $sure = $confidence >= MENTORA_CHAT_MIN_CONFIDENCE
        || ($confidence >= MENTORA_CHAT_CLEAR_CONFIDENCE && $confidence >= MENTORA_CHAT_CLEAR_LEAD * $runnerUp);
    if (!$sure && $features && !array_diff($features, MENTORA_CHAT_ABOUT_WORDS)) {
        [$topicId, $confidence, $sure] = ['about', (float) ($guess['about'] ?? 0.0), true];
    }

    if (!$sure && $confidence >= MENTORA_CHAT_MAYBE_CONFIDENCE) {
        $maybe = array_slice(array_keys(array_filter($guess, static fn(float $p): bool => $p >= MENTORA_CHAT_MAYBE_CONFIDENCE * 0.75)), 0, 3);
        $maybe = array_values(array_filter($maybe, static fn(string $id): bool => !in_array($id, ['greeting', 'thanks', 'goodbye', 'ok'], true)));
        if ($maybe) {
            return [
                'topic' => null,
                'title' => 'Did you mean…?',
                'answer' => 'I want to make sure I get this right. Did you mean one of these?',
                'link' => null,
                'confidence' => round($confidence, 3),
                'suggestions' => array_map('mentora_brain_chat_ask', $maybe),
            ];
        }
    }

    if (!$sure || !isset($knowledge['topics'][$topicId])) {
        return [
            'topic' => null,
            'title' => 'Sorry, I didn’t catch that',
            'answer' => "Sorry, I didn't quite catch that, and I'd rather not guess.\n\nI can help with:\n- applying and requirements\n- the Employee VA and internship pathways\n- training, hours and pay\n- how Mentora works\n\nFor anything else, the Mentora team is at $email.",
            'link' => null,
            'confidence' => round($confidence, 3),
            'suggestions' => ['What is Mentora?', 'How does it work as a VA trainee?', 'How do I apply?'],
        ];
    }

    $topic = $knowledge['topics'][$topicId];
    $answer = $topic['answer'];
    if (isset($topic['fact'])) {
        // History is "founded" + "history"; the CEO topic is "ceo". Never guessed when empty.
        $parts = array_filter(array_map(
            static fn(string $key): string => trim((string) ($company[$key] ?? '')),
            $topicId === 'history' ? ['founded', 'history'] : [$topic['fact']]
        ), 'strlen');
        $answer = $parts
            ? implode("\n\n", $parts)
            : "Good question! I don't have that information yet, so I won't guess.\n\nPlease email $email and the Mentora team will be glad to answer.";
    }
    if (isset($topic['adds'])) {
        $extra = trim((string) ($company[$topic['adds']] ?? ''));
        $extra = $extra !== '' ? $extra : (string) ($topic['adds_missing'] ?? '');
        if ($extra !== '') {
            $answer .= "\n\n" . $extra;
        }
    }

    return [
        'topic' => $topicId,
        'title' => $topic['title'],
        'answer' => $answer,
        'link' => isset($topic['link']) ? ['label' => $topic['link'][0], 'href' => $topic['link'][1]] : null,
        'confidence' => round($confidence, 3),
        'suggestions' => [],
    ];
}

/** Company facts still empty in knowledge.php (shown to HR on the Mentora Brain page). */
function mentora_brain_chat_missing_facts(): array
{
    $company = mentora_brain_knowledge()['company'];
    $labels = ['ceo' => 'CEO / leadership', 'founded' => 'When Mentora was founded', 'history' => 'History', 'team' => 'Team / people', 'office' => 'Office address'];

    return array_values(array_filter($labels, static fn(string $key): bool => trim((string) ($company[$key] ?? '')) === '', ARRAY_FILTER_USE_KEY));
}
