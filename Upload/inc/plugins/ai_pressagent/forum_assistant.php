<?php
/**
 * MyBB AI PressAgent - Forum Assistant, Auto-Responder, Thread Summarizer & Seeder
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

class AIPressAgent_ForumAssistant
{
    /** @var DB_Base */
    protected $db;

    /** @var AIPressAgent_LLM_Client */
    protected $llm;

    /** @var AIPressAgent_KnowledgeBase */
    protected $kb;

    /** @var array */
    protected $settings;

    public function __construct($db, AIPressAgent_LLM_Client $llm, AIPressAgent_KnowledgeBase $kb, array $settings = array())
    {
        $this->db = $db;
        $this->llm = $llm;
        $this->kb = $kb;
        $this->settings = $settings;
    }

    /**
     * Determine whether an incoming post/thread should trigger an AI reply.
     *
     * @param array $context ['fid' => int, 'tid' => int, 'uid' => int, 'is_new_thread' => bool, 'message' => string]
     * @return bool
     */
    public function shouldReply(array $context)
    {
        if (empty($this->settings['ai_pressagent_enabled']) || empty($this->settings['ai_pressagent_autoreply_enabled'])) {
            return false;
        }

        $botUid = $this->getBotUserId();
        $authorUid = isset($context['uid']) ? (int)$context['uid'] : 0;
        if ($botUid > 0 && $authorUid === $botUid) {
            // Prevent infinite bot self-reply loops
            return false;
        }

        $fid = isset($context['fid']) ? (int)$context['fid'] : 0;
        if (!$this->isForumAllowed($fid, 'ai_pressagent_autoreply_forums')) {
            return false;
        }

        $mode = isset($this->settings['ai_pressagent_autoreply_mode'])
            ? (string)$this->settings['ai_pressagent_autoreply_mode']
            : 'threads_and_mentions';

        $isNewThread = !empty($context['is_new_thread']);
        $isMentioned = $this->containsBotMention(isset($context['message']) ? (string)$context['message'] : '');

        if ($mode === 'mentions_only') {
            return $isMentioned;
        }

        if ($mode === 'new_threads_only') {
            return $isNewThread;
        }

        if ($mode === 'all_posts') {
            return $this->withinThreadReplyCap(isset($context['tid']) ? (int)$context['tid'] : 0);
        }

        // Default: threads_and_mentions
        if ($isNewThread || $isMentioned) {
            return $this->withinThreadReplyCap(isset($context['tid']) ? (int)$context['tid'] : 0);
        }

        return false;
    }

    /**
     * Generate and publish an AI reply to an existing MyBB thread.
     *
     * @param int $tid
     * @param int $triggerPid
     * @return array ['ok' => bool, 'pid' => int, 'error' => string|null]
     */
    public function replyToThread($tid, $triggerPid = 0)
    {
        $tid = (int)$tid;
        if ($tid <= 0) {
            return array('ok' => false, 'pid' => 0, 'error' => 'Invalid thread ID.');
        }

        $threadQ = $this->db->simple_select('threads', '*', 'tid = ' . $tid . ' AND visible = 1', array('limit' => 1));
        $thread = $this->db->fetch_array($threadQ);
        if (!$thread) {
            return array('ok' => false, 'pid' => 0, 'error' => 'Thread not found or not visible.');
        }

        $botUser = $this->resolveBotAccount();
        if (!$botUser) {
            return array('ok' => false, 'pid' => 0, 'error' => 'Bot user account could not be resolved.');
        }

        // Gather up to 12 most recent visible posts in this thread for conversation memory
        $posts = array();
        $postsQ = $this->db->simple_select(
            'posts',
            'pid, uid, username, dateline, message',
            'tid = ' . $tid . ' AND visible = 1',
            array('order_by' => 'dateline', 'order_dir' => 'DESC', 'limit' => 12)
        );
        while ($p = $this->db->fetch_array($postsQ)) {
            $posts[] = $p;
        }
        $posts = array_reverse($posts);

        if (empty($posts)) {
            return array('ok' => false, 'pid' => 0, 'error' => 'No visible posts in thread.');
        }

        $latestMessage = (string)$posts[count($posts) - 1]['message'];
        $kbEntries = $this->kb->searchRelevant($thread['subject'], $latestMessage, (int)$thread['fid'], 4);
        $kbBlock = $this->kb->formatForPrompt($kbEntries);

        $persona = isset($this->settings['ai_pressagent_persona']) && trim((string)$this->settings['ai_pressagent_persona']) !== ''
            ? trim((string)$this->settings['ai_pressagent_persona'])
            : 'You are a helpful, accurate, and friendly community assistant on this MyBB forum.';

        $systemPrompt = $persona . "\n\n"
            . "FORMATTING INSTRUCTIONS:\n"
            . "- Format your response using clean MyBB MyCode (BBCode) such as [b], [i], [code], [quote], [list][*][/list], and [url] where appropriate.\n"
            . "- Do NOT use Markdown headers (#) or triple-backtick fences; use [b]Section[/b] and [code]...[/code] instead.\n"
            . "- Keep your answer concise, practical, and directly responsive to the latest post in the thread.\n"
            . "- Never invent fake URLs or claim administrative actions you did not take.";

        if ($kbBlock !== '') {
            $systemPrompt .= "\n\n" . $kbBlock;
        }

        $transcript = array("Thread Subject: " . $thread['subject']);
        foreach ($posts as $idx => $post) {
            $roleLabel = ((int)$post['uid'] === (int)$botUser['uid']) ? $botUser['username'] . ' (You)' : $post['username'];
            $cleanMsg = substr(trim((string)$post['message']), 0, 1400);
            $transcript[] = "Post #" . ($idx + 1) . " by {$roleLabel}:\n{$cleanMsg}";
        }

        $userPrompt = implode("\n\n---\n\n", $transcript)
            . "\n\nWrite the next helpful forum reply as {$botUser['username']}:";

        $resp = $this->llm->chat(array(
            array('role' => 'system', 'content' => $systemPrompt),
            array('role' => 'user', 'content' => $userPrompt),
        ));

        $this->logApiCall('auto_reply', $resp, (int)$thread['fid'], $tid, (int)$triggerPid);

        if (!$resp['ok'] || trim($resp['content']) === '') {
            return array(
                'ok'    => false,
                'pid'   => 0,
                'error' => isset($resp['error']) ? $resp['error'] : 'Empty response from AI provider.',
            );
        }

        $replyBody = $this->normalizeToMyCode($resp['content']);
        if (!empty($this->settings['ai_pressagent_append_signature'])) {
            $replyBody .= "\n\n[size=x-small][i]Automated response by " . $botUser['username'] . " (AI Forum Agent). Mention @" . $botUser['username'] . " for follow-up help.[/i][/size]";
        }

        $subject = 'RE: ' . $thread['subject'];
        $insertResult = $this->insertMyBBReply((int)$thread['fid'], $tid, $subject, $replyBody, $botUser);

        return $insertResult;
    }

    /**
     * Generate or retrieve cached AI summary for a thread.
     *
     * @param int  $tid
     * @param bool $forceRefresh
     * @return array ['ok' => bool, 'summary_html' => string, 'summary_raw' => string, 'cached' => bool, 'updated_at' => int, 'error' => string|null]
     */
    public function summarizeThread($tid, $forceRefresh = false)
    {
        $tid = (int)$tid;
        if ($tid <= 0) {
            return array('ok' => false, 'summary_html' => '', 'summary_raw' => '', 'cached' => false, 'updated_at' => 0, 'error' => 'Invalid thread ID.');
        }

        $threadQ = $this->db->simple_select('threads', '*', 'tid = ' . $tid . ' AND visible = 1', array('limit' => 1));
        $thread = $this->db->fetch_array($threadQ);
        if (!$thread) {
            return array('ok' => false, 'summary_html' => '', 'summary_raw' => '', 'cached' => false, 'updated_at' => 0, 'error' => 'Thread not found.');
        }

        $lastPostTime = (int)$thread['lastpost'];

        if (!$forceRefresh && $this->db->table_exists('ai_pressagent_summaries')) {
            $cacheQ = $this->db->simple_select('ai_pressagent_summaries', '*', 'tid = ' . $tid, array('limit' => 1));
            $cached = $this->db->fetch_array($cacheQ);
            if ($cached && (int)$cached['lastpost_ref'] >= $lastPostTime && trim((string)$cached['summary']) !== '') {
                return array(
                    'ok'           => true,
                    'summary_raw'  => (string)$cached['summary'],
                    'summary_html' => $this->renderSummaryHtml((string)$cached['summary']),
                    'cached'       => true,
                    'updated_at'   => (int)$cached['updated_at'],
                    'error'        => null,
                );
            }
        }

        $posts = array();
        $postsQ = $this->db->simple_select(
            'posts',
            'username, dateline, message',
            'tid = ' . $tid . ' AND visible = 1',
            array('order_by' => 'dateline', 'order_dir' => 'ASC', 'limit' => 30)
        );
        while ($row = $this->db->fetch_array($postsQ)) {
            $posts[] = $row['username'] . ': ' . substr(trim((string)$row['message']), 0, 900);
        }

        if (empty($posts)) {
            return array('ok' => false, 'summary_html' => '', 'summary_raw' => '', 'cached' => false, 'updated_at' => 0, 'error' => 'No visible posts to summarize.');
        }

        $systemPrompt = "You summarize MyBB forum discussions clearly and accurately.\n"
            . "Produce a concise summary structured with:\n"
            . "1. TL;DR (1-2 sentences)\n"
            . "2. Key Takeaways / Proposed Solutions (3-5 bullet points starting with '- ')\n"
            . "3. Current Status (Resolved, Open Question, or Ongoing Debate).";

        $userPrompt = "Thread Title: " . $thread['subject'] . "\n\nPosts:\n" . implode("\n\n", $posts);

        $resp = $this->llm->chat(
            array(
                array('role' => 'system', 'content' => $systemPrompt),
                array('role' => 'user', 'content' => $userPrompt),
            ),
            array('temperature' => 0.3, 'max_tokens' => 500)
        );

        $this->logApiCall('summary', $resp, (int)$thread['fid'], $tid, 0);

        if (!$resp['ok'] || trim($resp['content']) === '') {
            return array(
                'ok'           => false,
                'summary_html' => '',
                'summary_raw'  => '',
                'cached'       => false,
                'updated_at'   => 0,
                'error'        => isset($resp['error']) ? $resp['error'] : 'Failed to generate summary.',
            );
        }

        $summaryText = trim($resp['content']);
        $now = TIME_NOW;

        if ($this->db->table_exists('ai_pressagent_summaries')) {
            $existingQ = $this->db->simple_select('ai_pressagent_summaries', 'id', 'tid = ' . $tid, array('limit' => 1));
            $existing = $this->db->fetch_array($existingQ);
            $row = array(
                'tid'          => $tid,
                'summary'      => $this->db->escape_string($summaryText),
                'lastpost_ref' => $lastPostTime,
                'updated_at'   => $now,
            );
            if ($existing) {
                $this->db->update_query('ai_pressagent_summaries', $row, 'id = ' . (int)$existing['id']);
            } else {
                $this->db->insert_query('ai_pressagent_summaries', $row);
            }
        }

        return array(
            'ok'           => true,
            'summary_raw'  => $summaryText,
            'summary_html' => $this->renderSummaryHtml($summaryText),
            'cached'       => false,
            'updated_at'   => $now,
            'error'        => null,
        );
    }

    /**
     * Generate and post a brand-new discussion topic into a target forum (Topic Seeder).
     *
     * @param int    $fid
     * @param string $topicBrief
     * @return array ['ok' => bool, 'tid' => int, 'subject' => string, 'error' => string|null]
     */
    public function seedDiscussionThread($fid, $topicBrief = '')
    {
        $fid = (int)$fid;
        if ($fid <= 0) {
            return array('ok' => false, 'tid' => 0, 'subject' => '', 'error' => 'Invalid target forum ID.');
        }

        $forumQ = $this->db->simple_select('forums', 'fid, name, description, type', 'fid = ' . $fid, array('limit' => 1));
        $forum = $this->db->fetch_array($forumQ);
        if (!$forum || $forum['type'] !== 'f') {
            return array('ok' => false, 'tid' => 0, 'subject' => '', 'error' => 'Target must be a postable forum (not a category).');
        }

        $botUser = $this->resolveBotAccount();
        if (!$botUser) {
            return array('ok' => false, 'tid' => 0, 'subject' => '', 'error' => 'Bot user account not configured or missing.');
        }

        // Avoid duplicate subjects by listing recent thread titles in that forum
        $recentTitles = array();
        $recentQ = $this->db->simple_select('threads', 'subject', 'fid = ' . $fid, array('order_by' => 'dateline', 'order_dir' => 'DESC', 'limit' => 8));
        while ($r = $this->db->fetch_array($recentQ)) {
            $recentTitles[] = '- ' . $r['subject'];
        }

        $systemPrompt = "You create engaging, thoughtful discussion starter threads for a MyBB community forum.\n"
            . "Return ONLY valid JSON with two keys:\n"
            . "- \"subject\": compelling forum thread title (max 85 chars)\n"
            . "- \"message\": engaging opening post formatted in MyBB MyCode ([b], [i], [list][*][/list]) ending with an open question inviting members to share their views.";

        $userPrompt = "Forum Name: " . $forum['name'] . "\n"
            . "Forum Description: " . strip_tags((string)$forum['description']) . "\n";
        if (trim($topicBrief) !== '') {
            $userPrompt .= "Requested Topic / Theme: " . trim($topicBrief) . "\n";
        }
        if (!empty($recentTitles)) {
            $userPrompt .= "Avoid duplicating these recent threads:\n" . implode("\n", $recentTitles) . "\n";
        }

        $resp = $this->llm->chat(
            array(
                array('role' => 'system', 'content' => $systemPrompt),
                array('role' => 'user', 'content' => $userPrompt),
            ),
            array('temperature' => 0.75, 'max_tokens' => 850, 'json_mode' => true)
        );

        $this->logApiCall('topic_seeder', $resp, $fid, 0, 0);

        if (!$resp['ok']) {
            return array('ok' => false, 'tid' => 0, 'subject' => '', 'error' => $resp['error']);
        }

        $parsed = AIPressAgent_LLM_Client::extractJsonObject($resp['content']);
        if (!is_array($parsed) || empty($parsed['subject']) || empty($parsed['message'])) {
            return array('ok' => false, 'tid' => 0, 'subject' => '', 'error' => 'AI did not return valid JSON with subject and message.');
        }

        $subject = trim(substr((string)$parsed['subject'], 0, 115));
        $message = $this->normalizeToMyCode((string)$parsed['message']);

        return $this->insertMyBBThread($fid, $subject, $message, $botUser);
    }

    /**
     * Enqueue a background task (auto-reply or topic seed) for MyBB Task Manager execution.
     *
     * @param string $jobType
     * @param array  $payload
     * @return int
     */
    public function enqueueJob($jobType, array $payload)
    {
        if (!$this->db->table_exists('ai_pressagent_queue')) {
            return 0;
        }

        $tid = isset($payload['tid']) ? (int)$payload['tid'] : 0;
        if ($jobType === 'auto_reply' && $tid > 0) {
            // Deduplicate pending auto_reply jobs for the same thread
            $dupQ = $this->db->simple_select(
                'ai_pressagent_queue',
                'id',
                "job_type = 'auto_reply' AND status = 'pending' AND ref_tid = " . $tid,
                array('limit' => 1)
            );
            $dup = $this->db->fetch_array($dupQ);
            if ($dup) {
                return (int)$dup['id'];
            }
        }

        return (int)$this->db->insert_query('ai_pressagent_queue', array(
            'job_type'   => $this->db->escape_string($jobType),
            'ref_tid'    => $tid,
            'ref_pid'    => isset($payload['pid']) ? (int)$payload['pid'] : 0,
            'payload'    => $this->db->escape_string(json_encode($payload)),
            'status'     => 'pending',
            'attempts'   => 0,
            'created_at' => TIME_NOW,
            'updated_at' => TIME_NOW,
        ));
    }

    /**
     * Process pending background jobs from `ai_pressagent_queue`.
     *
     * @param int $batchSize
     * @return int Number of processed jobs
     */
    public function processQueue($batchSize = 5)
    {
        if (!$this->db->table_exists('ai_pressagent_queue')) {
            return 0;
        }

        $q = $this->db->simple_select(
            'ai_pressagent_queue',
            '*',
            "status = 'pending' AND attempts < 3",
            array('order_by' => 'created_at', 'order_dir' => 'ASC', 'limit' => max(1, (int)$batchSize))
        );

        $processed = 0;
        while ($job = $this->db->fetch_array($q)) {
            $jobId = (int)$job['id'];
            $attempts = (int)$job['attempts'] + 1;

            $this->db->update_query('ai_pressagent_queue', array(
                'status'     => 'running',
                'attempts'   => $attempts,
                'updated_at' => TIME_NOW,
            ), 'id = ' . $jobId);

            $payload = json_decode((string)$job['payload'], true);
            if (!is_array($payload)) {
                $payload = array();
            }

            $ok = false;
            $err = '';

            if ($job['job_type'] === 'auto_reply') {
                $res = $this->replyToThread((int)$job['ref_tid'], (int)$job['ref_pid']);
                $ok = !empty($res['ok']);
                $err = isset($res['error']) ? (string)$res['error'] : '';
            } elseif ($job['job_type'] === 'seed_topic') {
                $fid = isset($payload['fid']) ? (int)$payload['fid'] : 0;
                $brief = isset($payload['brief']) ? (string)$payload['brief'] : '';
                $res = $this->seedDiscussionThread($fid, $brief);
                $ok = !empty($res['ok']);
                $err = isset($res['error']) ? (string)$res['error'] : '';
            }

            $newStatus = $ok ? 'completed' : ($attempts >= 3 ? 'failed' : 'pending');
            $this->db->update_query('ai_pressagent_queue', array(
                'status'     => $newStatus,
                'last_error' => $this->db->escape_string(substr($err, 0, 450)),
                'updated_at' => TIME_NOW,
            ), 'id = ' . $jobId);

            if ($ok) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * Insert a reply into MyBB using MyBB's native PostDataHandler.
     */
    protected function insertMyBBReply($fid, $tid, $subject, $message, array $botUser)
    {
        require_once MYBB_ROOT . 'inc/datahandlers/post.php';
        $posthandler = new PostDataHandler('insert');
        $posthandler->action = 'post';

        $postData = array(
            'tid'       => (int)$tid,
            'fid'       => (int)$fid,
            'subject'   => $subject,
            'uid'       => (int)$botUser['uid'],
            'username'  => $botUser['username'],
            'message'   => $message,
            'ipaddress' => my_inet_pton('127.0.0.1'),
            'dateline'  => TIME_NOW,
            'savedraft' => 0,
            'options'   => array(
                'signature'          => 1,
                'subscriptionmethod' => 0,
                'disablesmilies'     => 0,
            ),
        );

        $posthandler->set_data($postData);
        if (!$posthandler->validate_post()) {
            $errors = $posthandler->get_friendly_errors();
            return array('ok' => false, 'pid' => 0, 'error' => implode(' | ', $errors));
        }

        $info = $posthandler->insert_post();
        $pid = isset($info['pid']) ? (int)$info['pid'] : 0;

        return array('ok' => true, 'pid' => $pid, 'error' => null);
    }

    /**
     * Insert a new thread into MyBB using MyBB's native PostDataHandler.
     */
    protected function insertMyBBThread($fid, $subject, $message, array $botUser)
    {
        require_once MYBB_ROOT . 'inc/datahandlers/post.php';
        $posthandler = new PostDataHandler('insert');
        $posthandler->action = 'thread';

        $threadData = array(
            'fid'       => (int)$fid,
            'subject'   => $subject,
            'prefix'    => 0,
            'icon'      => 0,
            'uid'       => (int)$botUser['uid'],
            'username'  => $botUser['username'],
            'message'   => $message,
            'ipaddress' => my_inet_pton('127.0.0.1'),
            'dateline'  => TIME_NOW,
            'savedraft' => 0,
            'options'   => array(
                'signature'          => 1,
                'subscriptionmethod' => 0,
                'disablesmilies'     => 0,
            ),
        );

        $posthandler->set_data($threadData);
        if (!$posthandler->validate_thread()) {
            $errors = $posthandler->get_friendly_errors();
            return array('ok' => false, 'tid' => 0, 'subject' => $subject, 'error' => implode(' | ', $errors));
        }

        $info = $posthandler->insert_thread();
        $tid = isset($info['tid']) ? (int)$info['tid'] : 0;

        return array('ok' => true, 'tid' => $tid, 'subject' => $subject, 'error' => null);
    }

    /**
     * Resolve or auto-locate the MyBB user account acting as the AI Agent.
     *
     * @return array|null ['uid' => int, 'username' => string]
     */
    public function resolveBotAccount()
    {
        $uid = $this->getBotUserId();
        if ($uid > 0) {
            $q = $this->db->simple_select('users', 'uid, username', 'uid = ' . $uid, array('limit' => 1));
            $u = $this->db->fetch_array($q);
            if ($u) {
                return array('uid' => (int)$u['uid'], 'username' => (string)$u['username']);
            }
        }

        // Fallback to first administrator account if bot UID not found
        $q = $this->db->simple_select('users', 'uid, username', 'usergroup = 4', array('order_by' => 'uid', 'order_dir' => 'ASC', 'limit' => 1));
        $u = $this->db->fetch_array($q);
        if ($u) {
            return array('uid' => (int)$u['uid'], 'username' => (string)$u['username']);
        }

        return null;
    }

    /**
     * Return configured Bot UID.
     */
    public function getBotUserId()
    {
        return isset($this->settings['ai_pressagent_bot_uid']) ? (int)$this->settings['ai_pressagent_bot_uid'] : 0;
    }

    /**
     * Check whether message mentions `@BotUsername` or `@AI`.
     */
    public function containsBotMention($message)
    {
        $bot = $this->resolveBotAccount();
        $triggers = array('@ai', '@pressagent');
        if ($bot && !empty($bot['username'])) {
            $triggers[] = '@' . strtolower($bot['username']);
        }

        $customTrigger = isset($this->settings['ai_pressagent_mention_keyword'])
            ? trim((string)$this->settings['ai_pressagent_mention_keyword'])
            : '';
        if ($customTrigger !== '') {
            $triggers[] = strtolower($customTrigger);
        }

        $lower = strtolower((string)$message);
        foreach ($triggers as $t) {
            if ($t !== '' && strpos($lower, $t) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check MyBB forum selection setting (`-1` = all forums, empty = none, or comma-separated FIDs).
     */
    public function isForumAllowed($fid, $settingKey)
    {
        $val = isset($this->settings[$settingKey]) ? trim((string)$this->settings[$settingKey]) : '-1';
        if ($val === '-1' || strtolower($val) === 'all') {
            return true;
        }
        if ($val === '') {
            return false;
        }
        $fids = array_map('intval', explode(',', $val));
        return in_array((int)$fid, $fids, true);
    }

    /**
     * Cap maximum AI replies per single thread so long threads don't get spammed.
     */
    protected function withinThreadReplyCap($tid)
    {
        $maxReplies = isset($this->settings['ai_pressagent_max_replies_per_thread'])
            ? (int)$this->settings['ai_pressagent_max_replies_per_thread']
            : 5;
        if ($maxReplies <= 0 || $tid <= 0) {
            return true;
        }

        $botUid = $this->getBotUserId();
        if ($botUid <= 0) {
            return true;
        }

        $q = $this->db->simple_select('posts', 'COUNT(pid) AS cnt', 'tid = ' . (int)$tid . ' AND uid = ' . $botUid);
        $cnt = (int)$this->db->fetch_field($q, 'cnt');

        return $cnt < $maxReplies;
    }

    /**
     * Convert common Markdown artifacts into clean MyBB MyCode.
     */
    public static function normalizeToMyCode($text)
    {
        $out = trim((string)$text);

        // Convert fenced code blocks ```lang ... ``` -> [code]...[/code]
        $out = preg_replace('/```[a-zA-Z0-9_-]*\r?\n(.*?)```/s', "[code]\n$1[/code]", $out);

        // Convert **bold** -> [b]bold[/b]
        $out = preg_replace('/\*\*([^\*\n]+)\*\*/', '[b]$1[/b]', $out);

        // Convert Markdown headings ### Heading -> [b]Heading[/b]
        $out = preg_replace('/^#{1,4}\s+(.+)$/m', '[b]$1[/b]', $out);

        // Convert Markdown links [Label](https://...) -> [url=https://...]Label[/url]
        $out = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/', '[url=$2]$1[/url]', $out);

        return trim($out);
    }

    /**
     * Safely format plain/bullet summary text into escaped HTML for the thread summary box.
     */
    public static function renderSummaryHtml($raw)
    {
        $escaped = htmlspecialchars_uni((string)$raw);
        $escaped = preg_replace('/\*\*([^\*\n]+)\*\*/', '<strong>$1</strong>', $escaped);
        $lines = preg_split('/\r?\n/', $escaped);

        $html = array();
        $inList = false;

        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '') {
                if ($inList) {
                    $html[] = '</ul>';
                    $inList = false;
                }
                continue;
            }
            if (preg_match('/^[-*•]\s+(.+)$/', $trim, $m)) {
                if (!$inList) {
                    $html[] = '<ul style="margin:6px 0 8px 20px;padding:0;">';
                    $inList = true;
                }
                $html[] = '<li style="margin-bottom:4px;">' . $m[1] . '</li>';
            } else {
                if ($inList) {
                    $html[] = '</ul>';
                    $inList = false;
                }
                $html[] = '<p style="margin:6px 0;">' . $trim . '</p>';
            }
        }

        if ($inList) {
            $html[] = '</ul>';
        }

        return implode("\n", $html);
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
