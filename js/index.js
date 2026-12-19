$(document).ready(function () {

    function getSettings() {
        const el = document.querySelector("#imaticSlackData");
        if (el == null) {
            return;
        }

        return JSON.parse(el.dataset.data);
    }

    const settings = getSettings()

    var newButton = $("#notifyToSlack");

    // Move button — only on the single-issue view, where exactly one
    // "jump to bugnotes" link and one #notifyToSlack button exist. On
    // pages with many "#bugnotes" links (e.g. the issue list's bugnotes
    // count column), matching against all of them would make jQuery
    // clone the whole set into every matched parent.
    if (newButton.length) {
        var button = $("a[href$='#bugnotes']").first();
        button.after(newButton);

        newButton.click(function (event) {
            event.preventDefault();
            event.stopPropagation();


            let logo = $("#slackLogoButton")

            var rotation = 0;
            var interval = setInterval(function () {
                logo.css({
                    transform: "rotate(" + rotation + "deg)"
                });
                rotation += 10;
            }, 50);

            $.ajax({
                url: $(this).attr('href'),
                method: 'POST',
                success: function (response) {
                    if (response.status == 'success') {
                        $("#slackNotificationIcon").fadeIn().delay(1500).fadeOut();

                        clearInterval(interval);
                        logo.css({transform: "rotate(0deg)"});
                    } else {

                        $("#slackNotificationIconError").fadeIn().delay(1500).fadeOut();

                        clearInterval(interval);
                        logo.css({transform: "rotate(0deg)"});
                    }
                },
                error: function (jqXHR, textStatus, errorThrown) {
                    console.log(textStatus + ': ' + errorThrown);
                }
            });
        });
    }

    toggleList($('#show-channel-list'), $('#channel-list'))
    toggleList($('#show-assigned-list'), $('#assigned-list'))

    function toggleList(button, list) {
        button.click(function (e) {
            e.preventDefault();
            if (list.is(':visible')) {
                list.hide();
                $(this).find("i").toggleClass("fa-eye fa-eye-slash");
            } else {
                list.show();
                $(this).find("i").toggleClass("fa-eye-slash fa-eye");
            }
        });
    }


    // Bug reminder notification

    const form = $('form[action^="bug_reminder.php"]')

    form.each(function () {
        var form = $(this);


        var submitButton = form.find('input[type="submit"]');

        var iconImageSrc = settings.imatic_button_reminder_settings.iconSrc;
        var buttonText = settings.imatic_button_reminder_settings.text;

        var siblingButton = $('<button>').attr({
            'type': 'submit',
            'id': 'reminder-page-button',
            'class': 'btn btn-primary btn-white btn-round margin-left-8'
        });

        var iconImage = $('<img>').attr('src', iconImageSrc).css('margin-right', '5px'); // Zmeniť hodnotu podľa potreby

        siblingButton.append(iconImage);

        siblingButton.append(buttonText);

        submitButton.after(siblingButton);


        siblingButton.on('click', function (e) {
            e.preventDefault()

            form.append($('<input>').attr({
                'type': 'hidden',
                'name': 'slack_notify',
                'value': 'true'
            }));


            form.submit();
        })
    })


    // Slack notification with the text of a single note
    //
    // The plugin renders each button in a hidden table row of its own (the
    // core event fires between rows); move it next to the note's Edit /
    // Delete buttons and drop the helper row.
    $('.imatic-slack-note-btn').each(function () {
        const button = $(this);
        const sourceRow = button.closest('tr');
        const actions = $('#c' + button.data('bugnoteId')).find('.btn-group').first();

        if (actions.length) {
            actions.append($('<div class="pull-left">').append(button));
        }
        sourceRow.remove();
    });

    $(document).on('click', '.imatic-slack-note-btn', function (event) {
        event.preventDefault();
        openBugnoteDialog($(this).data('bugnoteId'));
    });

    function openBugnoteDialog(bugnoteId) {
        const config = settings.bugnote;
        const lang = config.lang;

        $.ajax({
            url: config.url,
            method: 'GET',
            dataType: 'json',
            data: {bugnote_id: bugnoteId}
        }).done(function (data) {
            showBugnoteDialog(bugnoteId, data);
        }).fail(function () {
            window.alert(lang.error);
        });
    }

    function showBugnoteDialog(bugnoteId, data) {
        const config = settings.bugnote;
        const lang = config.lang;

        $('#imaticSlackNoteModal').remove();

        const list = $('<div class="imatic-slack-recipients">');
        data.recipients.forEach(function (recipient) {
            const checkbox = $('<input type="checkbox" class="ace">')
                .val(recipient.id)
                .prop('checked', recipient.selected);

            list.append(
                $('<div class="checkbox">').append(
                    $('<label>').append(
                        checkbox,
                        $('<span class="lbl">').text(' ' + recipient.name)
                    )
                )
            );
        });

        const body = $('<div class="modal-body">').append($('<p>').text(lang.hint));
        if (data.recipients.length) {
            body.append(list);
        } else {
            body.append($('<p class="text-warning">').text(lang.noCandidates));
        }
        if (data.withoutChannel.length) {
            body.append($('<p class="small lighter imatic-slack-without-channel">')
                .text(lang.withoutChannel + ' ' + data.withoutChannel.join(', ')));
        }
        const result = $('<div class="alert hidden imatic-slack-result">');
        body.append(result);

        const sendButton = $('<button type="button" class="btn btn-primary btn-white btn-round">').text(lang.send);
        const modal = $('<div class="modal fade" id="imaticSlackNoteModal" tabindex="-1" role="dialog">').append(
            $('<div class="modal-dialog" role="document">').append(
                $('<div class="modal-content">').append(
                    $('<div class="modal-header">').append(
                        $('<button type="button" class="close" data-dismiss="modal">').html('&times;'),
                        $('<h4 class="modal-title">').text(lang.title)
                    ),
                    body,
                    $('<div class="modal-footer">').append(
                        $('<button type="button" class="btn btn-default btn-white btn-round" data-dismiss="modal">').text(lang.cancel),
                        sendButton
                    )
                )
            )
        );

        function selectedIds() {
            return list.find('input:checked').map(function () {
                return $(this).val();
            }).get();
        }

        function refreshSendButton() {
            sendButton.prop('disabled', selectedIds().length === 0);
        }

        function showResult(type, lines) {
            result.removeClass('hidden alert-success alert-danger').addClass('alert-' + type).empty();
            lines.forEach(function (line) {
                result.append($('<div>').text(line));
            });
        }

        list.on('change', 'input', refreshSendButton);
        refreshSendButton();

        sendButton.on('click', function () {
            const payload = {bugnote_id: bugnoteId, to: selectedIds()};
            payload[config.tokenName] = data.token;

            // The token is single-use, so the dialog sends once; to send
            // again the user reopens it.
            sendButton.prop('disabled', true);
            list.find('input').prop('disabled', true);

            $.ajax({
                url: config.url,
                method: 'POST',
                dataType: 'json',
                data: payload
            }).done(function (response) {
                const lines = [];
                if (response.sent.length) {
                    lines.push(lang.sent + ' ' + response.sent.join(', '));
                }
                if (response.failed.length) {
                    lines.push(lang.failed + ' ' + response.failed.join(', '));
                }
                if (response.status === 'success') {
                    showResult('success', lines);
                    setTimeout(function () {
                        modal.modal('hide');
                    }, 1500);
                } else {
                    showResult('danger', lines.length ? lines : [lang.error]);
                }
            }).fail(function () {
                showResult('danger', [lang.error]);
            });
        });

        modal.on('hidden.bs.modal', function () {
            modal.remove();
        });

        modal.appendTo(document.body).modal('show');
    }


    // Interface for other plugins (ImaticSubprojects lists notes of its own):
    // the dialog above for any note the current user may notify about. The
    // server decides who may (pages/bugnote_slack.php), the caller only asks.
    if (settings && settings.bugnote) {
        window.ImaticSlack = {
            openNoteDialog: function (bugnoteId) {
                openBugnoteDialog(parseInt(bugnoteId, 10));
            }
        };
        document.dispatchEvent(new CustomEvent('imatic-slack:ready'));
    }


    // Show icon after username if user has channel
    const recipientElement = $("#recipient");
    if (recipientElement.length > 0) {
        const recipients = $("#recipient option")

        recipients.each(function () {
            const _this = $(this)
            const imaticUsersWithAssignedChannels = settings.imatic_users_with_assigned_channels
            const imaticTextAfterRecipientIfHasChannel = settings.imatic_text_after_recipient_if_has_channel

            const recipientId = parseInt($(this).val())
            var text = _this.text();

            if (userHasAssignChannel(imaticUsersWithAssignedChannels, recipientId)) {
                _this.html(text + ' ' + imaticTextAfterRecipientIfHasChannel);
            }
        });


        // Check users if has assigned channel
        var selectElement = document.getElementById("recipient");
        var selectedOptions = [];

        var options = selectElement.options;
        for (var i = 0; i < options.length; i++) {
            options[i].addEventListener("click", function () {
                selectedOptions = Array.from(options)
                    .filter(option => option.selected)
                    .map(option => option.value);

                var usersWithAssignChannel = selectedOptions.filter(function (userId) {
                    return userHasAssignChannel(settings.imatic_users_with_assigned_channels, userId);
                });

                var allUsersHaveAssignChannel = usersWithAssignChannel.length === selectedOptions.length;

                var slackButton = $('#' + settings.imatic_button_reminder_settings.id);

                // If is in plugin config is true button be disabled if one of users does not have channel
                if (settings.imatic_button_reminder_settings.disable_if_user_not_have_assign_channel == true) {
                    if (!allUsersHaveAssignChannel) {
                        slackButton.prop("disabled", true);
                    } else {
                        slackButton.prop("disabled", false);
                    }
                }
            });
        }

    }
    // End Check users if has assigned channel

    function userHasAssignChannel(imaticUsersWithAssignedChannels, userId) {
        userId = parseInt(userId)

        imaticUsersWithAssignedChannels = imaticUsersWithAssignedChannels.map(function(value) {
            return parseInt(value);
        });

        return Object.values(imaticUsersWithAssignedChannels).includes(userId);

    }
})
;
