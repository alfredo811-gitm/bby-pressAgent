<?php
/**
 * MyBB AI PressAgent - Content Moderation & Spam Analysis Engine
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

class AIPressAgent_Moderator
{
    /** @var DB_Base */
    protected $db;

    /** @var AIPressAgent_LLM_Client */
    protected $llm;

    /** @var array */
    protected $settings;

    public function __construct($db, AIPressAgent_LLM_Client $llm, array $settings = array())
    {
        $this->db = $db;
        $this->llm = $llm;
        $this->settings = $settings;
    }

    /**
     * Evaluate incoming forum post/thread content using fast heuristics + LLM classifier.
     *
     * @param array $postData ['subject' => string, 'message' => string, 'uid' => int, 'username' => string, 'fid' => int, 'user_postnum' => int]
     * @return array ['decision' => 'allow'|'queue'|'block', 'score' => int, 'categories' => array, 'reason' => string, 'source' => string]
     */
    public function evaluateContent(array $postData)
    {
        $subject = isset($postData['subject']) ? trim((string)$postData['subject']) : '';
        $message = isset($postData['message']) ? trim((string)$postData['message']) : '';
        $userPostNum = isset($postData['user_postnum']) ? (int)$postData['user_postnum'] : 0;

        // Step 1: Fast local heuristic check before calling remote API
        $heuristic = $this->runLocalHeuristics($subject, $message, $userPostNum);
        if ($heuristic['score'] >= 90) {
            return array(
                'decision'   => $this->mapScoreToDecision($heuristic['score']),
                'score'      => $heuristic['score'],
                'categories' => $heuristic['categories'],
                'reason'     => $heuristic['reason'],
                'source'     => 'heuristic',
            );
        }

        // Step 2: AI moderation classifier
        $customRules = isset($this->settings['ai_pressagent_mod_rules'])
            ? trim((string)$this->settings['ai_pressagent_mod_rules'])
            : '';

        $systemPrompt = "You are an expert forum content moderator for a MyBB community.\n"
            . "Analyze the user submission and return ONLY a strict JSON object with these keys:\n"
            . "- \"score\": integer 0 to 100 (0 = completely safe/constructive, 50 = borderline/suspicious, 85+ = severe spam/abuse/phishing/toxicity)\n"
            . "- \"categories\": array of strings from [\"spam\", \"scam_phishing\", \"harassment\", \"hate_speech\", \"nsfw\", \"off_topic\", \"self_promo\", \"clean\"]\n"
            . "- \"reason\": concise 1-sentence explanation suitable for a moderation log.\n";

        if ($customRules !== '') {
            $systemPrompt .= "\nCOMMUNITY-SPECIFIC MODERATION RULES:\n" . $customRules;
        }

        $userPayload = "Author Post Count: {$userPostNum}\n"
            . "Subject: " . substr($subject, 0, 300) . "\n"
            . "Content:\n" . substr($message, 0, 3500);

        $resp = $this->llm->chat(
            array(
                array('role' => 'system', 'content' => $systemPrompt),
                array('role' => 'user', 'content' => $userPayload),
            ),
            array(
                'temperature' => 0.1,
                'max_tokens'  => 260,
                'json_mode'   => true,
            )
        );

        $this->logApiCall('moderation', $resp, isset($postData['fid']) ? (int)$postData['fid'] : 0, 0, 0);

        if (!$resp['ok']) {
            // Fail open or fallback to heuristic score so forum posting doesn't break on API outage
            return array(
                'decision'   => $this->mapScoreToDecision($heuristic['score']),
                'score'      => $heuristic['score'],
                'categories' => $heuristic['categories'],
                'reason'     => $heuristic['score'] > 0 ? $heuristic['reason'] : 'AI provider unavailable; fallback clean pass.',
                'source'     => 'fallback',
            );
        }

        $parsed = AIPressAgent_LLM_Client::extractJsonObject($resp['content']);
        if (!is_array($parsed) || !isset($parsed['score'])) {
            return array(
                'decision'   => $this->mapScoreToDecision($heuristic['score']),
                'score'      => $heuristic['score'],
                'categories' => $heuristic['categories'],
                'reason'     => 'Unparseable AI moderation response; applied heuristic baseline.',
                'source'     => 'fallback',
            );
        }

        $aiScore = max(0, min(100, (int)$parsed['score']));
        $finalScore = max($heuristic['score'], $aiScore);
        $categories = isset($parsed['categories']) && is_array($parsed['categories'])
            ? array_values(array_unique(array_map('strval', $parsed['categories'])))
            : $heuristic['categories'];
        $reason = isset($parsed['reason']) ? trim((string)$parsed['reason']) : 'Flagged by AI moderation policy.';

        return array(
            'decision'   => $this->mapScoreToDecision($finalScore),
            'score'      => $finalScore,
            'categories' => $categories,
            'reason'     => $reason,
            'source'     => 'llm',
        );
    }

    /**
     * Record a moderation event into the Moderation Queue table for Admin CP inspection.
     *
     * @param array $context
     * @param array $result
     * @return int
     */
    public function recordModerationFlag(array $context, array $result)
    {
        if (!$this->db->table_exists('ai_pressagent_modflags')) {
            return 0;
        }

        $row = array(
            'tid'        => isset($context['tid']) ? (int)$context['tid'] : 0,
            'pid'        => isset($context['pid']) ? (int)$context['pid'] : 0,
            'fid'        => isset($context['fid']) ? (int)$context['fid'] : 0,
            'uid'        => isset($context['uid']) ? (int)$context['uid'] : 0,
            'username'   => $this->db->escape_string(isset($context['username']) ? (string)$context['username'] : 'Guest'),
            'subject'    => $this->db->escape_string(substr(isset($context['subject']) ? (string)$context['subject'] : '', 0, 250)),
            'excerpt'    => $this->db->escape_string(substr(isset($context['message']) ? (string)$context['message'] : '', 0, 1000)),
            'score'      => isset($result['score']) ? (int)$result['score'] : 0,
            'categories' => $this->db->escape_string(implode(',', isset($result['categories']) ? $result['categories'] : array())),
            'reason'     => $this->db->escape_string(substr(isset($result['reason']) ? (string)$result['reason'] : '', 0, 450)),
            'decision'   => $this->db->escape_string(isset($result['decision']) ? (string)$result['decision'] : 'queue'),
            'status'     => 'open',
            'created_at' => TIME_NOW,
        );

        return (int)$this->db->insert_query('ai_pressagent_modflags', $row);
    }

    /**
     * Convert numeric risk score (0-100) into MyBB moderation decision based on settings.
     *
     * @param int $score
     * @return string 'allow'|'queue'|'block'
     */
    protected function mapScoreToDecision($score)
    {
        $actionMode = isset($this->settings['ai_pressagent_mod_action'])
            ? (string)$this->settings['ai_pressagent_mod_action']
            : 'queue';

        $thresholdQueue = isset($this->settings['ai_pressagent_mod_threshold'])
            ? (int)$this->settings['ai_pressagent_mod_threshold']
            : 65;
        $thresholdBlock = min(98, max($thresholdQueue + 20, 88));

        if ($score < $thresholdQueue) {
            return 'allow';
        }

        if ($actionMode === 'log_only') {
            return 'allow';
        }

        if ($actionMode === 'block' || ($actionMode === 'smart' && $score >= $thresholdBlock)) {
            return 'block';
        }

        return 'queue';
    }

    /**
     * Fast local spam/link-flooding heuristics.
     *
     * @param string $subject
     * @param string $message
     * @param int    $userPostNum
     * @return array
     */
    protected function runLocalHeuristics($subject, $message, $userPostNum)
    {
        $combined = $subject . "\n" . $message;
        $score = 0;
        $categories = array();
        $reasons = array();

        // Count external links from first-time posters
        $urlCount = preg_match_all('#https?://[^\s\[\]<>"]+#i', $combined, $m);
        if ($userPostNum <= 1 && $urlCount >= 4) {
            $score += 65;
            $categories[] = 'spam';
            $reasons[] = 'New account posting multiple external URLs (' . $urlCount . ').';
        } elseif ($urlCount >= 10) {
            $score += 45;
            $categories[] = 'spam';
            $reasons[] = 'Excessive URL count (' . $urlCount . ').';
        }

        // Blocked keyword list from plugin settings
        $blockedWordsRaw = isset($this->settings['ai_pressagent_blocked_keywords'])
            ? trim((string)$this->settings['ai_pressagent_blocked_keywords'])
            : '';

        if ($blockedWordsRaw !== '') {
            $lines = preg_split('/[\r\n,]+/', $blockedWordsRaw, -1, PREG_SPLIT_NO_EMPTY);
            $lowerText = strtolower($combined);
            foreach ($lines as $phrase) {
                $phrase = strtolower(trim($phrase));
                if ($phrase !== '' && strpos($lowerText, $phrase) !== false) {
                    $score = max($score, 92);
                    $categories[] = 'spam';
                    $reasons[] = 'Matched blocked keyword/phrase: "' . $phrase . '".';
                    break;
                }
            }
        }

        return array(
            'score'      => min(100, $score),
            'categories' => empty($categories) ? array('clean') : array_values(array_unique($categories)),
            'reason'     => empty($reasons) ? 'Clean heuristic check.' : implode(' ', $reasons),
        );
    }

    /**
     * Log LLM API call metrics.
     */
    protected function logApiCall($feature, array $resp, $fid = 0, $tid = 0, $pid = 0)
    {
        if (!$this->db->table_exists('ai_pressagent_logs')) {
            return;
        }

        $this->db->insert_query('ai_pressagent_logs', array(
            'feature'           => $this->db->escape_string($feature),
            'provider'          => $this->db->escape_string(isset($resp['provider']) ? $resp['provider'] : ''),
            'model'             => $this->db->escape_string(isset($resp['model']) ? $resp['model'] : ''),
            'fid'               => (int)$fid,
            'tid'               => (int)$tid,
            'pid'               => (int)$pid,
            'prompt_tokens'     => isset($resp['prompt_tokens']) ? (int)$resp['prompt_tokens'] : 0,
            'completion_tokens' => isset($resp['completion_tokens']) ? (int)$resp['completion_tokens'] : 0,
            'latency_ms'        => isset($resp['latency_ms']) ? (int)$resp['latency_ms'] : 0,
            'status'            => !empty($resp['ok']) ? 'ok' : 'error',
            'details'           => $this->db->escape_string(!empty($resp['ok']) ? substr($resp['content'], 0, 450) : (string)$resp['error']),
            'created_at'        => TIME_NOW,
        ));
    }
}
