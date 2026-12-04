<?php
/**
 * Slack notification with the text of one note.
 *
 * GET  bugnote_id        -> recipients to offer, the preselected ones and a form token
 * POST bugnote_id, to[]  -> sends the note to the chosen users' Slack channels
 *
 * Only Slack is involved: no e-mail, no new note, no history entry.
 */

require_api('access_api.php');
require_api('bug_api.php');
require_api('bugnote_api.php');
require_api('form_api.php');
require_api('mention_api.php');

function imatic_slack_json($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit();
}

auth_ensure_user_authenticated();

$f_bugnote_id = gpc_get_int('bugnote_id');
$t_plugin = plugin_get();

if (!bugnote_exists($f_bugnote_id)) {
    imatic_slack_json(array('status' => 'error'), 404);
}

# Thresholds and the project's channel are resolved against the issue's project.
$t_bug_id = (int)bugnote_get_field($f_bugnote_id, 'bug_id');
global $g_project_override;
$g_project_override = (int)bug_get_field($t_bug_id, 'project_id');

if (!$t_plugin->canNotifyBugnote($f_bugnote_id)) {
    imatic_slack_json(array('status' => 'error'), 403);
}

$t_candidates = $t_plugin->getBugnoteRecipientCandidates($f_bugnote_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    form_security_validate(ImaticSlackPlugin::BUGNOTE_FORM);

    # Only users offered by the dialog can be addressed.
    $t_to = array_values(array_intersect(
        array_unique(gpc_get_int_array('to', array())),
        array_keys($t_candidates)
    ));
    if (empty($t_to)) {
        imatic_slack_json(array('status' => 'error'), 400);
    }

    $t_result = $t_plugin->sendBugnoteToSlack($f_bugnote_id, $t_to);
    form_security_purge(ImaticSlackPlugin::BUGNOTE_FORM);

    imatic_slack_json(array(
        'status' => empty($t_result['failed']) ? 'success' : 'error',
        'sent' => $t_result['sent'],
        'failed' => $t_result['failed'],
    ));
}

$t_suggested = $t_plugin->getBugnoteSuggestedRecipients($f_bugnote_id);

$t_recipients = array();
foreach ($t_candidates as $t_user_id => $t_name) {
    $t_recipients[] = array(
        'id' => $t_user_id,
        'name' => $t_name,
        'selected' => in_array($t_user_id, $t_suggested),
    );
}

$t_without_channel = array();
foreach ($t_suggested as $t_user_id) {
    if (!isset($t_candidates[$t_user_id]) && user_exists($t_user_id)) {
        $t_without_channel[] = user_get_name($t_user_id);
    }
}

imatic_slack_json(array(
    'status' => 'success',
    'token' => form_security_token(ImaticSlackPlugin::BUGNOTE_FORM),
    'recipients' => $t_recipients,
    'withoutChannel' => $t_without_channel,
));
