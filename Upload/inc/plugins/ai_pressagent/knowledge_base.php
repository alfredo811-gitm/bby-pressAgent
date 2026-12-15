<?php
/**
 * MyBB AI PressAgent - Knowledge Base & Context Retriever (RAG)
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

class AIPressAgent_KnowledgeBase
{
    /** @var DB_Base */
    protected $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Retrieve top matching active knowledge base entries for a forum topic/message.
     *
     * @param string $subject
     * @param string $message
     * @param int    $fid
     * @param int    $limit
     * @return array
     */
    public function searchRelevant($subject, $message, $fid = 0, $limit = 4)
    {
        if (!$this->db->table_exists('ai_pressagent_kb')) {
            return array();
        }

        $tokens = $this->extractKeywords($subject . ' ' . $message);
        $query = $this->db->simple_select(
            'ai_pressagent_kb',
            '*',
            'active = 1',
            array('order_by' => 'priority', 'order_dir' => 'DESC')
        );

        $scored = array();
        while ($row = $this->db->fetch_array($query)) {
            $rowForums = trim((string)$row['forums']);
            if ($rowForums !== '' && $rowForums !== 'all' && $fid > 0) {
                $allowedFids = array_map('intval', explode(',', $rowForums));
                if (!in_array((int)$fid, $allowedFids, true)) {
                    continue;
                }
            }

            $score = (int)$row['priority'] * 2;
            $haystackTitle = strtolower((string)$row['title'] . ' ' . (string)$row['tags']);
            $haystackBody = strtolower((string)$row['content']);

            foreach ($tokens as $tok) {
                if (strpos($haystackTitle, $tok) !== false) {
                    $score += 6;
                }
                if (strpos($haystackBody, $tok) !== false) {
                    $score += 2;
                }
            }

            if ($score > 0 || (int)$row['always_include'] === 1) {
                if ((int)$row['always_include'] === 1) {
                    $score += 100;
                }
                $row['_score'] = $score;
                $scored[] = $row;
            }
        }

        usort($scored, function ($a, $b) {
            return $b['_score'] <=> $a['_score'];
        });

        return array_slice($scored, 0, max(1, (int)$limit));
    }

    /**
     * Format retrieved KB entries as a prompt context block.
     *
     * @param array $entries
     * @return string
     */
    public function formatForPrompt(array $entries)
    {
        if (empty($entries)) {
            return '';
        }

        $blocks = array("FORUM KNOWLEDGE BASE & OFFICIAL GUIDELINES:");
        foreach ($entries as $idx => $entry) {
            $num = $idx + 1;
            $blocks[] = "[KB #{$num}: " . trim($entry['title']) . "]\n" . trim($entry['content']);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Save (insert or update) a Knowledge Base entry.
     *
     * @param array $data
     * @param int   $id
     * @return int
     */
    public function saveEntry(array $data, $id = 0)
    {
        $record = array(
            'title'          => $this->db->escape_string(trim((string)(isset($data['title']) ? $data['title'] : ''))),
            'tags'           => $this->db->escape_string(trim((string)(isset($data['tags']) ? $data['tags'] : ''))),
            'content'        => $this->db->escape_string(trim((string)(isset($data['content']) ? $data['content'] : ''))),
            'forums'         => $this->db->escape_string(trim((string)(isset($data['forums']) ? $data['forums'] : 'all'))),
            'priority'       => isset($data['priority']) ? max(0, min(100, (int)$data['priority'])) : 5,
            'always_include' => !empty($data['always_include']) ? 1 : 0,
            'active'         => isset($data['active']) ? ((int)$data['active'] ? 1 : 0) : 1,
            'updated_at'     => TIME_NOW,
        );

        if ((int)$id > 0) {
            $this->db->update_query('ai_pressagent_kb', $record, 'id = ' . (int)$id);
            return (int)$id;
        }

        $record['created_at'] = TIME_NOW;
        return (int)$this->db->insert_query('ai_pressagent_kb', $record);
    }

    /**
     * Delete a Knowledge Base entry.
     *
     * @param int $id
     */
    public function deleteEntry($id)
    {
        $this->db->delete_query('ai_pressagent_kb', 'id = ' . (int)$id);
    }

    /**
     * Extract meaningful lowercase keywords for lightweight lexical scoring.
     *
     * @param string $text
     * @return array
     */
    protected function extractKeywords($text)
    {
        $stopWords = array(
            'the', 'and', 'for', 'with', 'that', 'this', 'from', 'have', 'your',
            'what', 'when', 'where', 'which', 'how', 'can', 'will', 'would',
            'could', 'should', 'about', 'into', 'there', 'their', 'they', 'them',
            'need', 'help', 'please', 'anyone', 'know', 'does', 'forum', 'post',
        );

        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\s_-]/', ' ', (string)$text));
        $parts = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY);
        $keywords = array();

        foreach ($parts as $word) {
            if (strlen($word) < 3 || in_array($word, $stopWords, true)) {
                continue;
            }
            $keywords[$word] = true;
            if (count($keywords) >= 24) {
                break;
            }
        }

        return array_keys($keywords);
    }
}
