<?php
/**
 * MyBB Admin CP Control Center - AI PressAgent
 *
 * Accessible via: Admin CP -> Tools & Maintenance -> AI PressAgent
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

global $db, $mybb, $lang, $page;

$lang->load('ai_pressagent');

require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/knowledge_base.php';
require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/moderator.php';
require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/forum_assistant.php';

$llm = new AIPressAgent_LLM_Client($mybb->settings);
$kb = new AIPressAgent_KnowledgeBase($db);
$moderator = new AIPressAgent_Moderator($db, $llm, $mybb->settings);
$assistant = new AIPressAgent_ForumAssistant($db, $llm, $kb, $mybb->settings);

$baseUrl = 'index.php?module=tools-ai_pressagent';
$page->add_breadcrumb_item($lang->ai_pressagent_menu, $baseUrl);

$action = $mybb->get_input('action');
if ($action === '') {
    $action = 'overview';
}

// Handle POST Actions
$playgroundResult = null;

if ($mybb->request_method === 'post') {
    verify_post_check($mybb->get_input('my_post_key'));

    // 1. Save Knowledge Base Entry
    if ($action === 'kb_save') {
        $id = $mybb->get_input('kb_id', MyBB::INPUT_INT);
        $title = trim($mybb->get_input('title'));
        $content = trim($mybb->get_input('content'));

        if ($title === '' || $content === '') {
            flash_message('Title and content are required for a Knowledge Base entry.', 'error');
            admin_redirect($baseUrl . '&action=kb');
        }

        $kb->saveEntry(array(
            'title'          => $title,
            'tags'           => $mybb->get_input('tags'),
            'content'        => $content,
            'forums'         => $mybb->get_input('forums') !== '' ? $mybb->get_input('forums') : 'all',
            'priority'       => $mybb->get_input('priority', MyBB::INPUT_INT),
            'always_include' => $mybb->get_input('always_include', MyBB::INPUT_INT),
            'active'         => $mybb->get_input('active', MyBB::INPUT_INT),
        ), $id);

        flash_message($lang->ai_pressagent_saved_kb, 'success');
        admin_redirect($baseUrl . '&action=kb');
    }

    // 2. Delete Knowledge Base Entry
    if ($action === 'kb_delete') {
        $id = $mybb->get_input('kb_id', MyBB::INPUT_INT);
        if ($id > 0) {
            $kb->deleteEntry($id);
        }
        flash_message($lang->ai_pressagent_deleted_kb, 'success');
        admin_redirect($baseUrl . '&action=kb');
    }

    // 3. Resolve / Dismiss / Approve Moderation Flag
    if ($action === 'mod_resolve') {
        $flagId = $mybb->get_input('flag_id', MyBB::INPUT_INT);
        $resolution = $mybb->get_input('resolution'); // approve_post | dismiss | confirm_block

        if ($flagId > 0 && $db->table_exists('ai_pressagent_modflags')) {
            $flagQ = $db->simple_select('ai_pressagent_modflags', '*', 'id = ' . $flagId, array('limit' => 1));
            $flag = $db->fetch_array($flagQ);

            if ($flag) {
                if ($resolution === 'approve_post' && (int)$flag['pid'] > 0) {
                    require_once MYBB_ROOT . 'inc/class_moderation.php';
                    $mod = new Moderation();
                    $mod->approve_posts(array((int)$flag['pid']));
                } elseif ($resolution === 'soft_delete' && (int)$flag['pid'] > 0) {
                    require_once MYBB_ROOT . 'inc/class_moderation.php';
                    $mod = new Moderation();
                    $mod->soft_delete_posts(array((int)$flag['pid']));
                }

                $db->update_query('ai_pressagent_modflags', array(
                    'status' => $db->escape_string($resolution === 'approve_post' ? 'approved' : 'resolved'),
                ), 'id = ' . $flagId);
            }
        }

        flash_message($lang->ai_pressagent_mod_resolved, 'success');
        admin_redirect($baseUrl . '&action=moderation');
    }

    // 4. Generate Seeded Discussion Thread On-Demand
    if ($action === 'seeder') {
        $fid = $mybb->get_input('fid', MyBB::INPUT_INT);
        $brief = trim($mybb->get_input('topic_brief'));
        $res = $assistant->seedDiscussionThread($fid, $brief);

        if (!empty($res['ok'])) {
            flash_message($lang->sprintf($lang->ai_pressagent_seeded_success, (int)$res['tid']), 'success');
            admin_redirect($baseUrl . '&action=seeder');
        } else {
            flash_message('Topic Seeder Error: ' . htmlspecialchars_uni($res['error']), 'error');
            admin_redirect($baseUrl . '&action=seeder');
        }
    }

    // 5. Run Provider Playground Test
    if ($action === 'playground') {
        $mode = $mybb->get_input('test_mode');
        $promptText = trim($mybb->get_input('test_prompt'));
        if ($promptText === '') {
            $promptText = 'Hello! Summarize how you can help manage our MyBB community forum in 3 bullet points.';
        }

        if ($mode === 'moderation') {
            $playgroundResult = array(
                'type' => 'moderation',
                'data' => $moderator->evaluateContent(array(
                    'subject'      => 'Playground Test Submission',
                    'message'      => $promptText,
                    'user_postnum' => 1,
                )),
            );
        } else {
            $kbMatches = $kb->searchRelevant('Playground Query', $promptText, 0, 3);
            $sys = trim((string)$mybb->settings['ai_pressagent_persona']);
            if ($sys === '') {
                $sys = 'You are a helpful MyBB forum AI assistant.';
            }
            $kbFormatted = $kb->formatForPrompt($kbMatches);
            if ($kbFormatted !== '') {
                $sys .= "\n\n" . $kbFormatted;
            }
            $resp = $llm->chat(array(
                array('role' => 'system', 'content' => $sys),
                array('role' => 'user', 'content' => $promptText),
            ));
            $playgroundResult = array(
                'type'       => 'chat',
                'data'       => $resp,
                'kb_matched' => count($kbMatches),
            );
        }
    }

    // 6. Process Pending Queue Now or Clear Logs
    if ($action === 'run_queue') {
        $count = $assistant->processQueue(10);
        flash_message($lang->sprintf($lang->ai_pressagent_queue_processed, $count), 'success');
        admin_redirect($baseUrl . '&action=queue');
    }

    if ($action === 'clear_logs') {
        if ($db->table_exists('ai_pressagent_logs')) {
            $db->delete_query('ai_pressagent_logs', '1=1');
        }
        flash_message($lang->ai_pressagent_logs_cleared, 'success');
        admin_redirect($baseUrl . '&action=queue');
    }
}

$page->output_header($lang->ai_pressagent_name);

$sub_tabs = array(
    'overview' => array(
        'title'       => $lang->ai_pressagent_tab_overview,
        'link'        => $baseUrl . '&action=overview',
        'description' => $lang->ai_pressagent_tab_overview_desc,
    ),
    'moderation' => array(
        'title'       => $lang->ai_pressagent_tab_moderation,
        'link'        => $baseUrl . '&action=moderation',
        'description' => $lang->ai_pressagent_tab_moderation_desc,
    ),
    'kb' => array(
        'title'       => $lang->ai_pressagent_tab_kb,
        'link'        => $baseUrl . '&action=kb',
        'description' => $lang->ai_pressagent_tab_kb_desc,
    ),
    'seeder' => array(
        'title'       => $lang->ai_pressagent_tab_seeder,
        'link'        => $baseUrl . '&action=seeder',
        'description' => $lang->ai_pressagent_tab_seeder_desc,
    ),
    'playground' => array(
        'title'       => $lang->ai_pressagent_tab_playground,
        'link'        => $baseUrl . '&action=playground',
        'description' => $lang->ai_pressagent_tab_playground_desc,
    ),
    'queue' => array(
        'title'       => $lang->ai_pressagent_tab_queue,
        'link'        => $baseUrl . '&action=queue',
        'description' => $lang->ai_pressagent_tab_queue_desc,
    ),
);

$activeTab = isset($sub_tabs[$action]) ? $action : 'overview';
$page->output_nav_tabs($sub_tabs, $activeTab);

// =========================================================================
// TAB 1: OVERVIEW & ANALYTICS
// =========================================================================
if ($activeTab === 'overview') {
    $totalCalls = 0;
    $totalTokens = 0;
    $openFlags = 0;
    $pendingJobs = 0;
    $kbCount = 0;

    if ($db->table_exists('ai_pressagent_logs')) {
        $q = $db->simple_select('ai_pressagent_logs', 'COUNT(id) AS cnt, SUM(prompt_tokens + completion_tokens) AS tok');
        $stats = $db->fetch_array($q);
        $totalCalls = (int)$stats['cnt'];
        $totalTokens = (int)$stats['tok'];
    }
    if ($db->table_exists('ai_pressagent_modflags')) {
        $q = $db->simple_select('ai_pressagent_modflags', 'COUNT(id) AS cnt', "status = 'open'");
        $openFlags = (int)$db->fetch_field($q, 'cnt');
    }
    if ($db->table_exists('ai_pressagent_queue')) {
        $q = $db->simple_select('ai_pressagent_queue', 'COUNT(id) AS cnt', "status = 'pending'");
        $pendingJobs = (int)$db->fetch_field($q, 'cnt');
    }
    if ($db->table_exists('ai_pressagent_kb')) {
        $q = $db->simple_select('ai_pressagent_kb', 'COUNT(id) AS cnt', 'active = 1');
        $kbCount = (int)$db->fetch_field($q, 'cnt');
    }

    $provider = htmlspecialchars_uni(strtoupper((string)$mybb->settings['ai_pressagent_provider']));
    $model = htmlspecialchars_uni($mybb->settings['ai_pressagent_model'] !== ''
        ? $mybb->settings['ai_pressagent_model']
        : AIPressAgent_LLM_Client::getDefaultModel($mybb->settings['ai_pressagent_provider']));
    $enabledBadge = !empty($mybb->settings['ai_pressagent_enabled'])
        ? '<span style="color:#15803d;font-weight:700;">ONLINE</span>'
        : '<span style="color:#b91c1c;font-weight:700;">DISABLED</span>';

    $botAccount = $assistant->resolveBotAccount();
    $botLabel = $botAccount
        ? htmlspecialchars_uni($botAccount['username']) . ' (UID #' . (int)$botAccount['uid'] . ')'
        : 'Not resolved';

    $table = new Table();
    $table->construct_header('Metric / Configuration', array('width' => '30%'));
    $table->construct_header('Status / Value', array('width' => '70%'));

    $table->construct_cell('<strong>Agent Operational Status</strong>');
    $table->construct_cell($enabledBadge . ' &mdash; <a href="index.php?module=config-settings">Configure Settings</a>');
    $table->construct_row();

    $table->construct_cell('<strong>Active AI Provider &amp; Model</strong>');
    $table->construct_cell($provider . ' &middot; <code>' . $model . '</code>');
    $table->construct_row();

    $table->construct_cell('<strong>Bot Forum Account</strong>');
    $table->construct_cell($botLabel);
    $table->construct_row();

    $table->construct_cell('<strong>Total AI API Calls / Tokens</strong>');
    $table->construct_cell(number_format($totalCalls) . ' requests &middot; ' . number_format($totalTokens) . ' total tokens');
    $table->construct_row();

    $table->construct_cell('<strong>Open Moderation Flags</strong>');
    $table->construct_cell(number_format($openFlags) . ' awaiting review (<a href="' . $baseUrl . '&amp;action=moderation">View Queue</a>)');
    $table->construct_row();

    $table->construct_cell('<strong>Active Knowledge Base Docs</strong>');
    $table->construct_cell(number_format($kbCount) . ' active entries (<a href="' . $baseUrl . '&amp;action=kb">Manage RAG Docs</a>)');
    $table->construct_row();

    $table->construct_cell('<strong>Pending Background Tasks</strong>');
    $table->construct_cell(number_format($pendingJobs) . ' queued job(s) (<a href="' . $baseUrl . '&amp;action=queue">Manage Queue</a>)');
    $table->construct_row();

    $table->output('AI PressAgent System Overview');
}

// =========================================================================
// TAB 2: MODERATION REVIEW QUEUE
// =========================================================================
if ($activeTab === 'moderation') {
    $table = new Table();
    $table->construct_header('Score', array('width' => '8%', 'class' => 'align_center'));
    $table->construct_header('Author &amp; Subject', array('width' => '24%'));
    $table->construct_header('AI Reason &amp; Excerpt', array('width' => '42%'));
    $table->construct_header('Status', array('width' => '10%', 'class' => 'align_center'));
    $table->construct_header('Actions', array('width' => '16%', 'class' => 'align_center'));

    $q = $db->simple_select('ai_pressagent_modflags', '*', '', array('order_by' => 'created_at', 'order_dir' => 'DESC', 'limit' => 40));
    $count = 0;
    while ($flag = $db->fetch_array($q)) {
        $count++;
        $score = (int)$flag['score'];
        $badgeColor = $score >= 85 ? '#dc2626' : ($score >= 60 ? '#d97706' : '#2563eb');

        $table->construct_cell('<span style="background:' . $badgeColor . ';color:#fff;padding:3px 8px;border-radius:12px;font-weight:bold;">' . $score . '/100</span>', array('class' => 'align_center'));

        $postLink = (int)$flag['pid'] > 0
            ? '<a href="../showthread.php?tid=' . (int)$flag['tid'] . '&amp;pid=' . (int)$flag['pid'] . '#pid' . (int)$flag['pid'] . '" target="_blank">' . htmlspecialchars_uni($flag['subject']) . '</a>'
            : htmlspecialchars_uni($flag['subject']);
        $table->construct_cell('<strong>' . $postLink . '</strong><br /><small>By ' . htmlspecialchars_uni($flag['username']) . ' &middot; ' . my_date('relative', $flag['created_at']) . '</small>');

        $cats = htmlspecialchars_uni($flag['categories']);
        $reason = htmlspecialchars_uni($flag['reason']);
        $excerpt = htmlspecialchars_uni(substr($flag['excerpt'], 0, 220));
        $table->construct_cell('<div><strong>[' . $cats . ']</strong> ' . $reason . '</div><div style="color:#555;font-size:12px;margin-top:4px;">' . $excerpt . '</div>');

        $table->construct_cell('<code>' . htmlspecialchars_uni($flag['decision']) . ' / ' . htmlspecialchars_uni($flag['status']) . '</code>', array('class' => 'align_center'));

        if ($flag['status'] === 'open') {
            $actionsHtml = '<form method="post" action="' . $baseUrl . '&amp;action=mod_resolve" style="margin:0;">'
                . '<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />'
                . '<input type="hidden" name="flag_id" value="' . (int)$flag['id'] . '" />'
                . '<select name="resolution" style="font-size:11px;margin-bottom:4px;">'
                . '<option value="approve_post">Approve Post</option>'
                . '<option value="soft_delete">Soft Delete Post</option>'
                . '<option value="dismiss">Mark Reviewed</option>'
                . '</select><br />'
                . '<input type="submit" class="submit_button" value="Apply" />'
                . '</form>';
        } else {
            $actionsHtml = '<span style="color:#6b7280;">Resolved</span>';
        }
        $table->construct_cell($actionsHtml, array('class' => 'align_center'));
        $table->construct_row();
    }

    if ($count === 0) {
        $table->construct_cell('No AI moderation flags recorded yet.', array('colspan' => 5, 'class' => 'align_center'));
        $table->construct_row();
    }

    $table->output('AI Content Moderation Flags');
}

// =========================================================================
// TAB 3: KNOWLEDGE BASE (RAG)
// =========================================================================
if ($activeTab === 'kb') {
    $editId = $mybb->get_input('edit_id', MyBB::INPUT_INT);
    $editRow = array(
        'id'             => 0,
        'title'          => '',
        'tags'           => '',
        'content'        => '',
        'forums'         => 'all',
        'priority'       => 10,
        'always_include' => 0,
        'active'         => 1,
    );

    if ($editId > 0) {
        $eq = $db->simple_select('ai_pressagent_kb', '*', 'id = ' . $editId, array('limit' => 1));
        $found = $db->fetch_array($eq);
        if ($found) {
            $editRow = $found;
        }
    }

    $form = new Form($baseUrl . '&amp;action=kb_save', 'post');
    echo $form->generate_hidden_field('kb_id', (int)$editRow['id']);

    $formContainer = new FormContainer($editRow['id'] > 0 ? 'Edit Knowledge Base Document #' . (int)$editRow['id'] : 'Add Knowledge Base Document (RAG Context)');
    $formContainer->output_row('Document Title <em>*</em>', 'Short descriptive title (e.g., "Server Rules", "VIP Billing FAQ").', $form->generate_text_box('title', $editRow['title']));
    $formContainer->output_row('Keywords / Search Tags', 'Comma-separated keywords matched against user questions.', $form->generate_text_box('tags', $editRow['tags']));
    $formContainer->output_row('Forum Scope', 'Use <code>all</code> for all forums, or comma-separated Forum IDs (e.g., <code>2,5,9</code>).', $form->generate_text_box('forums', $editRow['forums']));
    $formContainer->output_row('Priority (0-100)', 'Higher priority documents rank higher when multiple entries match.', $form->generate_numeric_field('priority', (int)$editRow['priority'], array('min' => 0, 'max' => 100)));
    $formContainer->output_row('Always Pin to Prompt?', 'Always inject this document into every AI reply regardless of keywords.', $form->generate_yes_no_radio('always_include', (int)$editRow['always_include']));
    $formContainer->output_row('Active?', 'Enable this document for AI retrieval.', $form->generate_yes_no_radio('active', (int)$editRow['active']));
    $formContainer->output_row('Reference Content <em>*</em>', 'Authoritative facts, troubleshooting steps, or policies the AI agent should cite.', $form->generate_text_area('content', $editRow['content'], array('rows' => 6, 'style' => 'width:98%;')));
    $formContainer->end();

    $buttons = array($form->generate_submit_button('Save Knowledge Entry'));
    $form->output_submit_wrapper($buttons);
    $form->end();

    echo '<br />';

    $table = new Table();
    $table->construct_header('Title &amp; Tags', array('width' => '32%'));
    $table->construct_header('Excerpt', array('width' => '38%'));
    $table->construct_header('Forums / Priority', array('width' => '14%', 'class' => 'align_center'));
    $table->construct_header('Actions', array('width' => '16%', 'class' => 'align_center'));

    $kbQ = $db->simple_select('ai_pressagent_kb', '*', '', array('order_by' => 'priority', 'order_dir' => 'DESC'));
    $kbRows = 0;
    while ($item = $db->fetch_array($kbQ)) {
        $kbRows++;
        $pin = (int)$item['always_include'] === 1 ? ' <span style="color:#7c3aed;font-weight:bold;">[PINNED]</span>' : '';
        $statusDot = (int)$item['active'] === 1 ? '&#9989; ' : '&#9940; ';
        $table->construct_cell($statusDot . '<strong>' . htmlspecialchars_uni($item['title']) . '</strong>' . $pin . '<br /><small>Tags: ' . htmlspecialchars_uni($item['tags']) . '</small>');
        $table->construct_cell(htmlspecialchars_uni(substr($item['content'], 0, 180)) . (strlen($item['content']) > 180 ? '...' : ''));
        $table->construct_cell('FIDs: <code>' . htmlspecialchars_uni($item['forums']) . '</code><br />Priority: ' . (int)$item['priority'], array('class' => 'align_center'));

        $delForm = '<a href="' . $baseUrl . '&amp;action=kb&amp;edit_id=' . (int)$item['id'] . '">Edit</a> &middot; '
            . '<form method="post" action="' . $baseUrl . '&amp;action=kb_delete" style="display:inline;">'
            . '<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />'
            . '<input type="hidden" name="kb_id" value="' . (int)$item['id'] . '" />'
            . '<input type="submit" value="Delete" style="background:none;border:none;color:#dc2626;cursor:pointer;text-decoration:underline;padding:0;" />'
            . '</form>';
        $table->construct_cell($delForm, array('class' => 'align_center'));
        $table->construct_row();
    }

    if ($kbRows === 0) {
        $table->construct_cell('No Knowledge Base entries created yet. Add your forum FAQs or rules above.', array('colspan' => 4, 'class' => 'align_center'));
        $table->construct_row();
    }
    $table->output('Stored Knowledge Base Entries');
}

// =========================================================================
// TAB 4: TOPIC SEEDER
// =========================================================================
if ($activeTab === 'seeder') {
    $forumOptions = array();
    $fq = $db->simple_select('forums', 'fid, name, type', "type = 'f'", array('order_by' => 'disporder', 'order_dir' => 'ASC'));
    while ($f = $db->fetch_array($fq)) {
        $forumOptions[(int)$f['fid']] = $f['name'] . ' (FID #' . (int)$f['fid'] . ')';
    }

    $form = new Form($baseUrl . '&amp;action=seeder', 'post');
    $formContainer = new FormContainer('Generate New AI Discussion Thread Now');
    $formContainer->output_row('Target Forum <em>*</em>', 'Choose the MyBB forum where the bot should publish a new discussion starter.', $form->generate_select_box('fid', $forumOptions));
    $formContainer->output_row('Optional Topic Brief / Angle', 'Leave blank to let the AI invent a fresh topic tailored to the forum description, or specify an angle (e.g., "Weekly showcase: what are you building this weekend?").', $form->generate_text_area('topic_brief', '', array('rows' => 4, 'style' => 'width:98%;')));
    $formContainer->end();

    $form->output_submit_wrapper(array($form->generate_submit_button('Generate & Publish Thread')));
    $form->end();
}

// =========================================================================
// TAB 5: PROVIDER PLAYGROUND
// =========================================================================
if ($activeTab === 'playground') {
    if ($playgroundResult !== null) {
        $resTable = new Table();
        $resTable->construct_header('Playground Execution Output');
        if ($playgroundResult['type'] === 'moderation') {
            $d = $playgroundResult['data'];
            $html = '<strong>Decision:</strong> <code>' . htmlspecialchars_uni($d['decision']) . '</code> &middot; '
                . '<strong>Risk Score:</strong> ' . (int)$d['score'] . '/100 &middot; '
                . '<strong>Source:</strong> ' . htmlspecialchars_uni($d['source']) . '<br />'
                . '<strong>Categories:</strong> ' . htmlspecialchars_uni(implode(', ', $d['categories'])) . '<br />'
                . '<strong>Reason:</strong> ' . htmlspecialchars_uni($d['reason']);
            $resTable->construct_cell($html);
        } else {
            $r = $playgroundResult['data'];
            if (!empty($r['ok'])) {
                $html = '<div style="margin-bottom:8px;"><strong>Provider:</strong> ' . htmlspecialchars_uni($r['provider'])
                    . ' (<code>' . htmlspecialchars_uni($r['model']) . '</code>) &middot; '
                    . '<strong>Latency:</strong> ' . (int)$r['latency_ms'] . ' ms &middot; '
                    . '<strong>Tokens:</strong> ' . (int)$r['prompt_tokens'] . ' in / ' . (int)$r['completion_tokens'] . ' out &middot; '
                    . '<strong>RAG Docs Injected:</strong> ' . (int)$playgroundResult['kb_matched'] . '</div>'
                    . '<pre style="white-space:pre-wrap;background:#f8fafc;border:1px solid #cbd5e1;padding:12px;border-radius:6px;">'
                    . htmlspecialchars_uni($r['content']) . '</pre>';
            } else {
                $html = '<span style="color:#dc2626;font-weight:bold;">Error:</span> ' . htmlspecialchars_uni($r['error']);
            }
            $resTable->construct_cell($html);
        }
        $resTable->construct_row();
        $resTable->output('Live Test Result');
        echo '<br />';
    }

    $form = new Form($baseUrl . '&amp;action=playground', 'post');
    $formContainer = new FormContainer('Test Configured AI Provider & Moderation Classifier');
    $formContainer->output_row('Test Mode', 'Test either conversational reply generation (with Knowledge Base RAG) or content moderation scoring.', $form->generate_select_box('test_mode', array(
        'chat'       => 'Forum Assistant Reply (with Knowledge Base RAG)',
        'moderation' => 'Content Moderation & Spam Classifier',
    ), $mybb->get_input('test_mode')));
    $formContainer->output_row('Sample Prompt / Post Text', 'Enter a sample member question or suspicious spam post to inspect how the AI responds.', $form->generate_text_area('test_prompt', $mybb->get_input('test_prompt'), array('rows' => 5, 'style' => 'width:98%;')));
    $formContainer->end();

    $form->output_submit_wrapper(array($form->generate_submit_button('Run Live Test')));
    $form->end();
}

// =========================================================================
// TAB 6: TASK QUEUE & AUDIT LOGS
// =========================================================================
if ($activeTab === 'queue') {
    echo '<div style="margin-bottom:14px;display:flex;gap:10px;">'
        . '<form method="post" action="' . $baseUrl . '&amp;action=run_queue" style="display:inline;">'
        . '<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />'
        . '<input type="submit" class="submit_button" value="Process Pending Queue Now" />'
        . '</form> '
        . '<form method="post" action="' . $baseUrl . '&amp;action=clear_logs" style="display:inline;">'
        . '<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />'
        . '<input type="submit" class="submit_button" value="Clear API Audit Logs" />'
        . '</form>'
        . '</div>';

    $qTable = new Table();
    $qTable->construct_header('ID', array('width' => '8%', 'class' => 'align_center'));
    $qTable->construct_header('Job Type', array('width' => '18%'));
    $qTable->construct_header('Target', array('width' => '18%'));
    $qTable->construct_header('Status / Attempts', array('width' => '18%', 'class' => 'align_center'));
    $qTable->construct_header('Last Error / Timestamp', array('width' => '38%'));

    $jq = $db->simple_select('ai_pressagent_queue', '*', '', array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 20));
    $jRows = 0;
    while ($job = $db->fetch_array($jq)) {
        $jRows++;
        $qTable->construct_cell('#' . (int)$job['id'], array('class' => 'align_center'));
        $qTable->construct_cell('<code>' . htmlspecialchars_uni($job['job_type']) . '</code>');
        $qTable->construct_cell('TID #' . (int)$job['ref_tid'] . ' / PID #' . (int)$job['ref_pid']);
        $qTable->construct_cell('<strong>' . htmlspecialchars_uni($job['status']) . '</strong> (' . (int)$job['attempts'] . '/3)', array('class' => 'align_center'));
        $errInfo = trim((string)$job['last_error']) !== '' ? '<div style="color:#dc2626;">' . htmlspecialchars_uni($job['last_error']) . '</div>' : '';
        $qTable->construct_cell($errInfo . '<small>' . my_date('relative', $job['updated_at']) . '</small>');
        $qTable->construct_row();
    }
    if ($jRows === 0) {
        $qTable->construct_cell('Background queue is empty.', array('colspan' => 5, 'class' => 'align_center'));
        $qTable->construct_row();
    }
    $qTable->output('Background Job Queue (Latest 20)');

    echo '<br />';

    $lTable = new Table();
    $lTable->construct_header('Time', array('width' => '14%'));
    $lTable->construct_header('Feature', array('width' => '14%'));
    $lTable->construct_header('Provider / Model', array('width' => '22%'));
    $lTable->construct_header('Tokens &amp; Latency', array('width' => '18%', 'class' => 'align_center'));
    $lTable->construct_header('Status &amp; Preview', array('width' => '32%'));

    $lq = $db->simple_select('ai_pressagent_logs', '*', '', array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 30));
    $lRows = 0;
    while ($log = $db->fetch_array($lq)) {
        $lRows++;
        $lTable->construct_cell('<small>' . my_date('relative', $log['created_at']) . '</small>');
        $lTable->construct_cell('<code>' . htmlspecialchars_uni($log['feature']) . '</code>');
        $lTable->construct_cell(htmlspecialchars_uni($log['provider']) . '<br /><small>' . htmlspecialchars_uni($log['model']) . '</small>');
        $lTable->construct_cell(((int)$log['prompt_tokens'] + (int)$log['completion_tokens']) . ' tok<br /><small>' . (int)$log['latency_ms'] . ' ms</small>', array('class' => 'align_center'));
        $statusColor = $log['status'] === 'ok' ? '#15803d' : '#dc2626';
        $lTable->construct_cell('<strong style="color:' . $statusColor . ';">' . strtoupper(htmlspecialchars_uni($log['status'])) . '</strong>: ' . htmlspecialchars_uni(substr($log['details'], 0, 140)));
        $lTable->construct_row();
    }
    if ($lRows === 0) {
        $lTable->construct_cell('No API calls logged yet.', array('colspan' => 5, 'class' => 'align_center'));
        $lTable->construct_row();
    }
    $lTable->output('AI Provider Audit Log (Latest 30)');
}

$page->output_footer();
