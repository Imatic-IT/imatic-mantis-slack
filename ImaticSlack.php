<?php
/**
 * Slack Integration
 * Copyright (C) Karim Ratib (karim.ratib@gmail.com)
 *
 * Slack Integration is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License 2
 * as published by the Free Software Foundation.
 *
 * Slack Integration is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Slack Integration; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA
 * or see http://www.gnu.org/licenses/.
 */

require 'core/functions.php';

class ImaticSlackPlugin extends MantisPlugin
{
    const BUGNOTE_FORM = 'plugin_ImaticSlack_bugnote_slack';

    var $skip = false;

    function register()
    {
        $this->name = plugin_lang_get('title');
        $this->description = plugin_lang_get('description');
        $this->page = 'config_page';
        $this->version = '2.3.0';
        $this->requires = array(
            'MantisCore' => '2.0.0',
        );
        $this->author = 'Karim Ratib, Imatic Software s.r.o.';
        $this->contact = 'karim.ratib@gmail.com, info@imatic.cz';
        $this->url = 'https://karimratib.me, https://www.imatic.cz/';
    }

    function install()
    {
        if (version_compare(PHP_VERSION, '5.3.0', '<')) {
            plugin_error('ERROR_PHP_VERSION');
            return false;
        }
        if (!extension_loaded('curl')) {
            plugin_error('ERROR_NO_CURL');
            return false;
        }
        return true;
    }

    function config()
    {
        return array(
            'url_webhooks' => array(),
            'url_webhook' => '',
            'bot_name' => 'mantis',
            'bot_icon' => '',
            'skip_private' => true,
            'skip_bulk' => true,
            'link_names' => false,
            'channels' => array(),
            'default_channel' => '#general',
            'usernames' => array(),
            'columns' => array(
                'status',
                'handler_id',
                'target_version',
                'priority',
                'severity',
            ),
            'notification_bug_report' => true,
            'notification_bug_update' => true,
            'notification_bug_deleted' => true,
            'notification_bugnote_add' => true,
            'notification_bugnote_edit' => true,
            'notification_bugnote_deleted' => true,
            'imatic_text_after_recipient_if_has_channel' => '( &#128172;  Slack )',
            'imatic_button_reminder_settings' => array(
                'text' => plugin_lang_get('imatic_bug_reminder_page_button'),
                'iconSrc' => plugin_file("slack-icon.png"),
                'disable_if_user_not_have_assign_channel' => false
            )

        );
    }

    function hooks()
    {
        return array(
            'EVENT_REPORT_BUG' => 'bug_report',
            'EVENT_UPDATE_BUG' => 'bug_update',
            'EVENT_BUG_DELETED' => 'bug_deleted',
            'EVENT_BUG_ACTION' => 'bug_action',
            'EVENT_BUGNOTE_ADD' => 'bugnote_add_edit',
            'EVENT_BUGNOTE_EDIT' => 'bugnote_add_edit',
            'EVENT_BUGNOTE_DELETED' => 'bugnote_deleted',
            'EVENT_BUGNOTE_ADD_FORM' => 'bugnote_add_form',
            'EVENT_VIEW_BUG_DETAILS' => 'bug_view_details',
            'EVENT_VIEW_BUGNOTE' => 'bugnote_view',
            'EVENT_LAYOUT_BODY_END' => 'layout_body_end_hook',
            'EVENT_CORE_READY' => 'event_core_ready',
        );
    }

    public function schema(): array
    {
        return [
            0 => ['CreateTableSQL', [db_get_table('plugin_imatic_slack_channels'), "
            	id								I		PRIMARY NOTNULL AUTOINCREMENT,
				channel_name        		    C(300),
				channel_webhook_url        		C(300)
			"]],
            1 => ['CreateTableSQL', [db_get_table('plugin_imatic_slack_assigned_channels'), "
            	id								I		PRIMARY NOTNULL AUTOINCREMENT,
				username		    C(300),
				user_id		            i,
				channel_id		        i,
				channel_name		    C(300),
				channel_webhook_url    C(300)
			"]]
        ];
    }


    function skip_private($bug_or_note)
    {
        return (
            $bug_or_note->view_state == VS_PRIVATE &&
            plugin_config_get('skip_private')
        );
    }

    function skip_event($event)
    {
        $configs = array(
            'EVENT_REPORT_BUG' => 'notification_bug_report',
            'EVENT_UPDATE_BUG' => 'notification_bug_update',
            'EVENT_BUG_DELETED' => 'notification_bug_deleted',
            'EVENT_BUGNOTE_ADD' => 'notification_bugnote_add',
            'EVENT_BUGNOTE_EDIT' => 'notification_bugnote_edit',
            'EVENT_BUGNOTE_DELETED' => 'notification_bugnote_deleted',
        );
        if (!array_key_exists($event, $configs)) return true;
        return !plugin_config_get($configs[$event]);
    }

    function bugnote_add_form($event, $bug_id)
    {
        if ($_SERVER['PHP_SELF'] !== '/bug_update_page.php') return;

        // The checkbox only suppresses the automatic notification to the
        // project's channel. Without a webhook for this project notify()
        // sends nothing, so there is nothing to skip.
        $project = project_get_name(bug_get_field($bug_id, 'project_id'));
        if (empty($this->get_webhook($project))) return;

        echo '<tr>';
        echo '<th class="category">' . plugin_lang_get('skip') . '</th>';
        echo '<td colspan="5">';
        echo '<label>';
        echo '<input ', helper_get_tab_index(), ' name="slack_skip" class="ace" type="checkbox" />';
        echo '<span class="lbl"></span>';
        echo '</label>';
        echo '</td></tr>';
    }

    function bug_report_update($event, $bug, $bug_id)
    {
        $this->skip = $this->skip ||
            gpc_get_bool('slack_skip') ||
            $this->skip_private($bug) ||
            $this->skip_event($event);

        $project = project_get_name($bug->project_id);
        $url = string_get_bug_view_url_with_fqdn($bug_id);
        $summary = $this->format_summary($bug);
        $reporter = $this->get_user_name(auth_get_current_user_id());
        $msg = sprintf(plugin_lang_get($event === 'EVENT_REPORT_BUG' ? 'bug_created' : 'bug_updated'),
            $project, $reporter, $url, $summary
        );
        $this->notify($msg, $this->get_webhook($project), $this->get_channel($project), $this->get_attachment($bug));
    }

    function bug_report($event, $bug, $bug_id)
    {
        $this->bug_report_update($event, $bug, $bug_id);
    }

    function bug_update($event, $bug_existing, $bug_updated)
    {
        $this->bug_report_update($event, $bug_updated, $bug_updated->id);
    }

    function bug_action($event, $action, $bug_id)
    {
        $this->skip = $this->skip ||
            gpc_get_bool('slack_skip') ||
            plugin_config_get('skip_bulk');

        if ($action !== 'DELETE') {
            $bug = bug_get($bug_id);
            $this->bug_report_update('EVENT_UPDATE_BUG', $bug, $bug_id);
        }
    }

    function bug_deleted($event, $bug_id)
    {
        $bug = bug_get($bug_id);

        $this->skip = $this->skip ||
            gpc_get_bool('slack_skip') ||
            $this->skip_private($bug) ||
            $this->skip_event($event);

        $project = project_get_name($bug->project_id);
        $reporter = $this->get_user_name(auth_get_current_user_id());
        $summary = $this->format_summary($bug);
        $msg = sprintf(plugin_lang_get('bug_deleted'), $project, $reporter, $summary);
        $this->notify($msg, $this->get_webhook($project), $this->get_channel($project));
    }

    function bugnote_add_edit($event, $bug_id, $bugnote_id, $files = null)
    {
        $bug = bug_get($bug_id);
        $bugnote = bugnote_get($bugnote_id);

        $this->skip = $this->skip ||
            gpc_get_bool('slack_skip') ||
            $this->skip_private($bug) ||
            $this->skip_private($bugnote) ||
            $this->skip_event($event);

        $url = string_get_bugnote_view_url_with_fqdn($bug_id, $bugnote_id);
        $project = project_get_name($bug->project_id);
        $summary = $this->format_summary($bug);
        $reporter = $this->get_user_name(auth_get_current_user_id());
        $note = bugnote_get_text($bugnote_id);
        $msg = sprintf(plugin_lang_get($event === 'EVENT_BUGNOTE_ADD' ? 'bugnote_created' : 'bugnote_updated'),
            $project, $reporter, $url, $summary
        );
        $this->notify($msg, $this->get_webhook($project), $this->get_channel($project), $this->get_text_attachment($this->bbcode_to_slack($note)));
    }

    function get_text_attachment($text)
    {
        $attachment = array('color' => '#3AA3E3', 'mrkdwn_in' => array('pretext', 'text', 'fields'));
        $attachment['fallback'] = $text . "\n";
        $attachment['text'] = $text;
        return $attachment;
    }

    function bugnote_deleted($event, $bug_id, $bugnote_id)
    {
        $bug = bug_get($bug_id);
        $bugnote = bugnote_get($bugnote_id);

        $this->skip = $this->skip ||
            gpc_get_bool('slack_skip') ||
            $this->skip_private($bug) ||
            $this->skip_private($bugnote) ||
            $this->skip_event($event);

        $project = project_get_name($bug->project_id);
        $url = string_get_bug_view_url_with_fqdn($bug_id);
        $summary = $this->format_summary($bug);
        $reporter = $this->get_user_name(auth_get_current_user_id());
        $msg = sprintf(plugin_lang_get('bugnote_deleted'), $project, $reporter, $url, $summary);
        $this->notify($msg, $this->get_webhook($project), $this->get_channel($project));
    }

    function format_summary($bug)
    {
        return bug_format_id($bug->id) . ': ' . $this->format_text($bug->summary);
    }

    function format_text($text)
    {
        return strip_tags(
            str_replace(
                array('&', '<', '>'),
                array('&amp;', '&lt;', '&gt;'),
                $this->bbcode_to_slack($text)
            )
        );
    }

    function get_attachment($bug)
    {
        $attachment = array('fallback' => '', 'color' => '#3AA3E3', 'mrkdwn_in' => array('pretext', 'text', 'fields'));
        $t_columns = (array)plugin_config_get('columns');
        foreach ($t_columns as $t_column) {
            $title = column_get_title($t_column);
            $value = $this->format_value($bug, $t_column);

            if ($title && $value) {
                $attachment['fallback'] .= $title . ': ' . $value . "\n";
                $attachment['fields'][] = array(
                    'title' => $title,
                    'value' => $value,
                    'short' => $this->is_field_short($t_column),
                );
            }
        }
        return $attachment;
    }

    function is_field_short($column)
    {
        $id = custom_field_get_id_from_name(str_replace('custom_', '', $column));
        if ($id) {
            $field = custom_field_get_definition($id);
            return $field['type'] != CUSTOM_FIELD_TYPE_TEXTAREA;
        }

        return !column_is_extended($column);
    }

    function format_value($bug, $field_name)
    {
        $self = $this;
        $values = array(
            'id' => function ($bug) {
                return sprintf('<%s|%s>', string_get_bug_view_url_with_fqdn($bug->id), $bug->id);
            },
            'project_id' => function ($bug) {
                return project_get_name($bug->project_id);
            },
            'reporter_id' => function ($bug) {
                return $this->get_user_name($bug->reporter_id);
            },
            'handler_id' => function ($bug) {
                return empty($bug->handler_id) ? plugin_lang_get('no_user') : $this->get_user_name($bug->handler_id);
            },
            'duplicate_id' => function ($bug) {
                return sprintf('<%s|%s>', string_get_bug_view_url_with_fqdn($bug->duplicate_id), $bug->duplicate_id);
            },
            'priority' => function ($bug) {
                return get_enum_element('priority', $bug->priority);
            },
            'severity' => function ($bug) {
                return get_enum_element('severity', $bug->severity);
            },
            'reproducibility' => function ($bug) {
                return get_enum_element('reproducibility', $bug->reproducibility);
            },
            'status' => function ($bug) {
                return get_enum_element('status', $bug->status);
            },
            'resolution' => function ($bug) {
                return get_enum_element('resolution', $bug->resolution);
            },
            'projection' => function ($bug) {
                return get_enum_element('projection', $bug->projection);
            },
            'category_id' => function ($bug) {
                return category_full_name($bug->category_id, false);
            },
            'eta' => function ($bug) {
                return get_enum_element('eta', $bug->eta);
            },
            'view_state' => function ($bug) {
                return $bug->view_state == VS_PRIVATE ? lang_get('private') : lang_get('public');
            },
            'sponsorship_total' => function ($bug) {
                return sponsorship_format_amount($bug->sponsorship_total);
            },
            'os' => function ($bug) {
                return $bug->os;
            },
            'os_build' => function ($bug) {
                return $bug->os_build;
            },
            'platform' => function ($bug) {
                return $bug->platform;
            },
            'version' => function ($bug) {
                return $bug->version;
            },
            'fixed_in_version' => function ($bug) {
                return $bug->fixed_in_version;
            },
            'target_version' => function ($bug) {
                return $bug->target_version;
            },
            'build' => function ($bug) {
                return $bug->build;
            },
            'summary' => function ($bug) use ($self) {
                return $self->format_summary($bug);
            },
            'last_updated' => function ($bug) {
                return date(config_get('short_date_format'), $bug->last_updated);
            },
            'date_submitted' => function ($bug) {
                return date(config_get('short_date_format'), $bug->date_submitted);
            },
            'due_date' => function ($bug) {
                return date(config_get('short_date_format'), $bug->due_date);
            },
            'description' => function ($bug) use ($self) {
                return $self->format_text($bug->description);
            },
            'steps_to_reproduce' => function ($bug) use ($self) {
                return $self->format_text($bug->steps_to_reproduce);
            },
            'additional_information' => function ($bug) use ($self) {
                return $self->format_text($bug->additional_information);
            },
        );
        // Discover custom fields.
        $t_related_custom_field_ids = custom_field_get_linked_ids($bug->project_id);
        foreach ($t_related_custom_field_ids as $t_id) {
            $t_def = custom_field_get_definition($t_id);
            $values['custom_' . $t_def['name']] = function ($bug) use ($t_id) {
                return custom_field_get_value($t_id, $bug->id);
            };
        }
        if (isset($values[$field_name])) {
            $func = $values[$field_name];
            return $func($bug);
        } else {
            return FALSE;
        }
    }

    function get_channel($project)
    {
        $channels = plugin_config_get('channels');
        return array_key_exists($project, $channels) ? $channels[$project] : plugin_config_get('default_channel');
    }

    function get_webhook($project)
    {
        $webhooks = plugin_config_get('url_webhooks');
        return array_key_exists($project, $webhooks) ? $webhooks[$project] : plugin_config_get('url_webhook');
    }

    function notify($msg, $webhook, $channel, $attachment = FALSE)
    {
        if ($this->skip) return;
        if (empty($channel)) return;
        if (empty($webhook)) return;

        $error = '';
        $result = $this->post_message($msg, $webhook, $channel, $attachment, $error);
        if ($result !== 'ok') {
            trigger_error($error, E_USER_WARNING);
            plugin_error('ERROR_CURL', E_USER_ERROR);
        }

        return $result;
    }

    /**
     * Posts one message to a Slack webhook. Unlike notify() it never raises
     * a Mantis error, so a caller sending to several recipients can go on
     * after one of them fails.
     *
     * @return string|bool Slack's response body ('ok' on success), false if the request failed
     */
    function post_message($msg, $webhook, $channel, $attachment = FALSE, &$error = '')
    {
        $ch = curl_init();
        // @see https://my.slack.com/services/new/incoming-webhook
        // remove istance and token and add plugin_Slack_url config , see configurations with url above
        $url = sprintf('%s', trim($webhook));
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $payload = array(
            'channel' => $channel,
            'username' => plugin_config_get('bot_name'),
            'text' => $msg,
            'link_names' => plugin_config_get('link_names'),
        );
        $bot_icon = trim(plugin_config_get('bot_icon'));
        if (empty($bot_icon)) {
            $payload['icon_url'] = 'https://raw.githubusercontent.com/infojunkie/MantisBT-Slack/master/mantis_logo.png';
        } elseif (preg_match('/^:[a-z0-9_\-]+:$/i', $bot_icon)) {
            $payload['icon_emoji'] = $bot_icon;
        } elseif ($bot_icon) {
            $payload['icon_url'] = trim($bot_icon);
        }
        if ($attachment) {
            $payload['attachments'] = array($attachment);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type:application/json'));
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $result = curl_exec($ch);
        if ($result !== 'ok') {
            $error = curl_errno($ch) . ': ' . curl_error($ch);
        }
        curl_close($ch);

        return $result;
    }

    function bbcode_to_slack($bbtext)
    {
        $bbtags = array(
            '[b]' => '*', '[/b]' => '* ',
            '[i]' => '_', '[/i]' => '_ ',
            '[u]' => '_', '[/u]' => '_ ',
            '[s]' => '~', '[/s]' => '~ ',
            '[sup]' => '', '[/sup]' => '',
            '[sub]' => '', '[/sub]' => '',

            '[list]' => '', '[/list]' => "\n",
            '[*]' => '• ',

            '[hr]' => "\n———\n",

            '[left]' => '', '[/left]' => '',
            '[right]' => '', '[/right]' => '',
            '[center]' => '', '[/center]' => '',
            '[justify]' => '', '[/justify]' => '',
        );

        $bbtext = str_ireplace(array_keys($bbtags), array_values($bbtags), $bbtext);

        $bbextended = array(
            "/\[code(.*?)\](.*?)\[\/code\]/is" => "```$2```",
            "/\[color(.*?)\](.*?)\[\/color\]/is" => "$2",
            "/\[size=(.*?)\](.*?)\[\/size\]/is" => "$2",
            "/\[highlight(.*?)\](.*?)\[\/highlight\]/is" => "$2",
            "/\[url](.*?)\[\/url]/i" => "<$1>",
            "/\[url=(.*?)\](.*?)\[\/url\]/i" => "<$1|$2>",
            "/\[email=(.*?)\](.*?)\[\/email\]/i" => "<mailto:$1|$2>",
            "/\[img\]([^[]*)\[\/img\]/i" => "<$1>",
        );

        foreach ($bbextended as $match => $replacement) {
            $bbtext = preg_replace($match, $replacement, $bbtext);
        }
        $bbtext = preg_replace_callback("/\[quote(=)?(.*?)\](.*?)\[\/quote\]/is",
            function ($matches) {
                if (!empty($matches[2]))
                    $result = "\n> _*" . $matches[2] . "* wrote:_\n> \n";
                $lines = explode("\n", $matches[3]);
                foreach ($lines as $line)
                    $result .= "> " . $line . "\n";
                return $result;
            }, $bbtext);
        return $bbtext;
    }

    function get_user_name($user_id)
    {
        $user = user_get_row($user_id);
        $username = $user['username'];
        $usernames = plugin_config_get('usernames');
        $username = array_key_exists($username, $usernames) ? $usernames[$username] : $username;
        return '<@' . $username . '>';
    }


    //----------------- Imatic Changes --------------
    function bug_view_details()
    {
        # an issue is being shown: its buttons and the reminder form need the script
        $this->requireAssets();

        if (isset($_GET['id'])) {
            $issue_id = $_GET['id'];
            $issue = bug_get_row($issue_id);

            $assignedUser = $this->userHasAssignedChannel($issue['handler_id']);
            if (!$assignedUser) {
                echo '<a id="notifyToSlack" class="disabled btn btn-primary btn-white btn-round btn-sm" href="">
                    <img id="slackLogoButton" src="' . plugin_file("slack-icon.png") . '" alt="">
                    ' . plugin_lang_get('imatic_user_does_not_has_assigned_channel') . '
                </a>';
                return false;
            }

            echo '<a id="notifyToSlack" class="btn btn-primary btn-white btn-round btn-sm" href="' . plugin_page('send_slack_reminder') . '&id=' . $issue_id . '">
                 <img id="slackLogoButton" src="' . plugin_file("slack-icon.png") . '" alt="">
                  ' . plugin_lang_get("imatic_send_slack_reminder") . '
                 <img style="display:none" id="slackNotificationIcon" src="' . plugin_file("img/notification.png") . '" alt="">
                 <img style="display:none" id="slackNotificationIconError" src="' . plugin_file("img/error-notification.png") . '" alt="">
        </a>';
        }
    }

    /**
     * Whether the current user may send a Slack notification about a note:
     * they must see the note and be allowed to send reminders on its issue.
     */
    public function canNotifyBugnote($bugnote_id)
    {
        $bug_id = bugnote_get_field($bugnote_id, 'bug_id');

        return access_has_bugnote_level(config_get('view_bug_threshold'), $bugnote_id)
            && access_has_bug_level(config_get('bug_reminder_threshold'), $bug_id);
    }

    /**
     * Renders the per-note "Slack notification" button. The event fires
     * between table rows, so the button is emitted in a hidden row of its
     * own and the script moves it next to the note's Edit / Delete buttons.
     */
    function bugnote_view($event, $bug_id, $bugnote_id, $private)
    {
        static $allowed = array();
        if (!isset($allowed[$bug_id])) {
            $allowed[$bug_id] = access_has_bug_level(config_get('bug_reminder_threshold'), $bug_id);
        }
        if (!$allowed[$bug_id]) return;

        $this->requireAssets();

        echo '<tr class="imatic-slack-note-source hidden"><td colspan="2">'
            . '<a href="#" class="btn btn-primary btn-white btn-round btn-xs imatic-slack-note-btn" data-bugnote-id="' . (int)$bugnote_id . '">'
            . '<img class="imatic-slack-note-icon" src="' . plugin_file('slack-icon.png') . '" alt=""> '
            . plugin_lang_get('imatic_bugnote_button')
            . '</a></td></tr>';
    }

    /**
     * Users a note can be sent to: everyone with an assigned Slack channel
     * who is enabled and allowed to see the note.
     *
     * @return array user id => display name, sorted by name
     */
    public function getBugnoteRecipientCandidates($bugnote_id)
    {
        $bug_id = bugnote_get_field($bugnote_id, 'bug_id');
        $project_id = bug_get_field($bug_id, 'project_id');

        $candidates = array();
        foreach ($this->getAllUsersWithAssignedChannel() as $user_id) {
            if (isset($candidates[$user_id])) continue;
            if (!user_exists($user_id) || !user_is_enabled($user_id)) continue;

            $threshold = config_get('view_bug_threshold', null, $user_id, $project_id);
            if (!access_has_bugnote_level($threshold, $bugnote_id, $user_id)) continue;

            $candidates[$user_id] = user_get_name($user_id);
        }
        uasort($candidates, 'strcasecmp');

        return $candidates;
    }

    /**
     * Who the note is most likely meant for, in this order: recipients of
     * the reminder (if the note is one), else users @mentioned in its text,
     * else the handler of the issue.
     *
     * @return int[] user ids
     */
    public function getBugnoteSuggestedRecipients($bugnote_id)
    {
        $bugnote = bugnote_get($bugnote_id);
        $ids = array();

        if ($bugnote->note_type == REMINDER) {
            $ids = array_filter(explode('|', trim((string)$bugnote->note_attr, '|')), 'strlen');
        }
        if (empty($ids)) {
            $ids = array_values(mention_get_users(bugnote_get_text($bugnote_id)));
        }
        if (empty($ids)) {
            $handler_id = (int)bug_get_field($bugnote->bug_id, 'handler_id');
            if ($handler_id) $ids = array($handler_id);
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Sends the text of a note to the Slack channels of the given users.
     * Nothing else happens: no e-mail, no new note, no history entry.
     * Users sharing one webhook get a single message mentioning all of them.
     *
     * @param int[] $user_ids
     * @return array ['sent' => string[], 'failed' => string[]] display names
     */
    public function sendBugnoteToSlack($bugnote_id, array $user_ids)
    {
        $bugnote = bugnote_get($bugnote_id);
        $bug = bug_get($bugnote->bug_id);
        $project = project_get_name($bug->project_id);
        $channel = $this->get_channel($project);
        $url = string_get_bugnote_view_url_with_fqdn($bug->id, $bugnote_id);
        $summary = $this->format_summary($bug);
        $sender = user_get_name(auth_get_current_user_id());

        $note = str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), bugnote_get_text($bugnote_id));
        $attachment = $this->get_text_attachment($this->bbcode_to_slack($note));

        $result = array('sent' => array(), 'failed' => array());

        $groups = array();
        foreach ($user_ids as $user_id) {
            $webhook = $this->getChannelUrlByReporterId($user_id);
            if (!$webhook) {
                $result['failed'][] = user_get_name($user_id);
                continue;
            }
            $groups[trim($webhook)][] = $user_id;
        }

        foreach ($groups as $webhook => $group) {
            $msg = sprintf(
                plugin_lang_get('imatic_bugnote_reminder'),
                $project,
                implode(' ', array_map(array($this, 'get_user_name'), $group)),
                $sender,
                $url,
                $summary
            );

            $error = '';
            $ok = $this->post_message($msg, $webhook, $channel, $attachment, $error) === 'ok';
            if (!$ok) {
                error_log('ImaticSlack: note ' . (int)$bugnote_id . ' not delivered to ' . implode(', ', array_map('user_get_name', $group)) . ' (' . $error . ')');
            }
            foreach ($group as $user_id) {
                $result[$ok ? 'sent' : 'failed'][] = user_get_name($user_id);
            }
        }

        return $result;
    }

    /**
     * Whether this page gets the plugin's script, its data and its stylesheet
     * (see layout_body_end_hook). They are not sent with every page: only
     * where something of the plugin is shown.
     */
    private $assetsRequired = false;

    /**
     * Asks for the plugin's script on the page being rendered. Called by the
     * plugin itself when it renders something the script serves, and by
     * other plugins that use window.ImaticSlack on a page of their own
     * (ImaticSubprojects). Has to be called before the end of <body>.
     */
    public function requireAssets()
    {
        $this->assetsRequired = true;
    }

    public function layout_body_end_hook($p_event)
    {
        # The reminder page (its Slack button and the recipients' marks) is
        # served by the script as well; it is recognised by its name in case
        # nothing of the issue view asked for the script.
        if (!$this->assetsRequired && basename((string)$_SERVER['SCRIPT_NAME']) !== 'bug_reminder_page.php') {
            return;
        }

        $t_data = htmlspecialchars(json_encode([
            'imatic_button_reminder_settings' => plugin_config_get('imatic_button_reminder_settings'),
            'imatic_users_with_assigned_channels' => $this->getAllUsersWithAssignedChannel(),
            'imatic_text_after_recipient_if_has_channel' => plugin_config_get('imatic_text_after_recipient_if_has_channel'),
            'bugnote' => [
                'url' => plugin_page('bugnote_slack', true),
                'tokenName' => self::BUGNOTE_FORM . '_token',
                'lang' => [
                    'title' => plugin_lang_get('imatic_bugnote_dialog_title'),
                    'hint' => plugin_lang_get('imatic_bugnote_dialog_hint'),
                    'noCandidates' => plugin_lang_get('imatic_bugnote_no_candidates'),
                    'withoutChannel' => plugin_lang_get('imatic_bugnote_without_channel'),
                    'send' => plugin_lang_get('imatic_bugnote_send'),
                    'cancel' => lang_get('cancel'),
                    'sent' => plugin_lang_get('imatic_bugnote_sent'),
                    'failed' => plugin_lang_get('imatic_bugnote_failed'),
                    'error' => plugin_lang_get('imatic_bugnote_error'),
                ],
            ],
        ]));


        echo '<script id="imaticSlackData" data-data="' . $t_data . '" src="' . plugin_file('imatic-slack.js') . '&v=' . $this->version . '"></script>
            <link rel="stylesheet" type="text/css" href="' . plugin_file('css/imatic-slack.css') . '&v=' . $this->version . '" />
            ';
    }

    public function addChanel($id)
    {
        return imaticAddChannel($id);
    }
    public function deleteChannel($id)
    {
        return imaticDeleteChanel($id);
    }
    public function assignChannel($data)
    {
        return imaticAssignChannel($data);
    }
    public function getAllChannels()
    {
        return imaticGetAllChannels();
    }

    public function getAllAssignedChannels()
    {
        return imaticGetAllAssignedChannels();
    }

    public function deleteAssignChannel($id)
    {
        return imaticDeleteAssignedChanel($id);
    }

    public function getChannelName($channelId)
    {
        $channels = imaticGetAllChannels();

        foreach ($channels as $key => $val) {
            if ($val['id'] === $channelId) {
                return $val['channel_name'];
            }
        }
        return false;
    }

    public function getChannelUrl($channelId)
    {
        $channels = imaticGetAllChannels();

        foreach ($channels as $key => $val) {
            if ($val['id'] === $channelId) {
                return $val['channel_webhook_url'];
            }
        }
        return false;
    }

    public function getChannelUrlByReporterId($reporterId)
    {
        $assigned = imaticGetAllAssignedChannels();

        foreach ($assigned as $key => $val) {
            if ((int)$val['user_id'] === (int)$reporterId) {
                return $val['channel_webhook_url'];
            }
        }
        return false;
    }

    public function userHasAssignedChannel($user_id)
    {
        $assigned = $this->getAllUsersWithAssignedChannel();

        $key = array_search($user_id, $assigned);

        if ($key !== false) {
            return true;
        } else {
            return false;
        }
    }

    public function getAllUsersWithAssignedChannel()
    {
        return imaticGetAllUsersWithAssignedChannel();
    }

    public function event_core_ready()
    {
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
        $url = $protocol . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];

        $file = basename(parse_url($url, PHP_URL_PATH));

        if ($file === 'bug_reminder.php') {

            if (isset($_POST) && !empty($_POST)) {
                if (isset($_POST['slack_notify']) && $_POST['slack_notify'] == true) {
                    $usersTo = $_POST['to'];
                    $bug = bug_get($_POST['bug_id']);
                    $project = project_get_name($bug->project_id);
                    $current_user = user_get_name(auth_get_current_user_id());

                    $summary = plugin_get()->format_summary($bug);

                    foreach ($usersTo as $userId) {
                        $url = string_get_bug_view_url_with_fqdn($_POST['bug_id']);
                        $webhook = plugin_get()->getChannelUrlByReporterId($userId);
                        $reminderedName = user_get_name($userId);

                        $bugText = '<@' . $reminderedName . '>' . ' ' . $_POST['bugnote_text'];

                        $msg = sprintf(
                                plugin_lang_get('imatic_bug_reminder_page_message'),
                                $project,
                                $current_user,
                                $url,
                                $summary
                            ) . ':' . "\n" . $bugText;

                        if ($webhook) {
                            $this->notify($msg, $webhook, plugin_get()->get_channel($project), plugin_get()->get_attachment($bug));
                        }
                    }
                }
            }
        }
    }
}
