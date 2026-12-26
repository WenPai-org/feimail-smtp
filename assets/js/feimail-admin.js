(function ($) {
    'use strict';

    $(function () {
        var cfg = window.feimail_smtp || {};
        var ajaxUrl = cfg.ajaxurl || '';
        var docsBase = cfg.docs_url || '';
        var currentTab = cfg.tab || 'config';
        var dt = null;

        function showNotice(message, isSuccess) {
            var $box = $('#feimail-smtp-notices');
            $box.empty();
            var $notice = $('<div>')
                .addClass('wenpai-notice ' + (isSuccess ? 'is-ok' : 'is-bad'))
                .attr('role', 'status');
            $('<p>').text(String(message || '')).appendTo($notice);
            $box.append($notice).show();
            window.setTimeout(function () {
                $box.fadeOut('slow', function () {
                    $(this).empty();
                });
            }, 4000);
        }

        $('#feimail-smtp-config-form').on('submit', function (e) {
            e.preventDefault();
            var $btn = $('#feimail-smtp-save-btn').prop('disabled', true);
            $.post(ajaxUrl, $(this).serialize())
                .done(function (res) {
                    var msg = (res && res.data && res.data.message) ? res.data.message : '操作完成。';
                    showNotice(msg, !!(res && res.success));
                })
                .fail(function () {
                    showNotice('网络请求失败，请稍后重试。', false);
                })
                .always(function () {
                    $btn.prop('disabled', false);
                });
        });

        $('#feimail-smtp-test-form').on('submit', function (e) {
            e.preventDefault();
            var $btn = $('#feimail-smtp-send-test-btn').prop('disabled', true);
            $.post(ajaxUrl, $(this).serialize())
                .done(function (res) {
                    var msg = (res && res.data && res.data.message) ? res.data.message : '测试请求已完成。';
                    showNotice(msg, !!(res && res.success));
                })
                .fail(function () {
                    showNotice('测试邮件请求失败，请检查网络连接。', false);
                })
                .always(function () {
                    $btn.prop('disabled', false);
                });
        });

        $('#configSelect').on('change', function () {
            var $opt = $(this).find('option:selected');
            var host = $opt.data('host') || '';
            var port = $opt.data('port') || '';
            var secure = $opt.data('secure') || '';
            var providerName = $opt.data('providerName') || '';
            var providerValue = $(this).val() || '';

            if (host) {
                $('#host').val(host);
            }
            if (port) {
                $('#feimail-smtp-port').val(port);
            }
            var secVal = secure === 'ssl' ? 'ssl' : (secure === 'tls' ? 'tls' : '');
            $('input[name="smtp_secure"][value="' + secVal + '"]').prop('checked', true);

            var $link = $('#provider-link').empty();
            var $tip = $('#provider-tip').empty();
            if (providerValue) {
                if (docsBase) {
                    $('<a>')
                        .attr('href', docsBase + '#' + encodeURIComponent(providerValue))
                        .attr('target', '_blank')
                        .attr('rel', 'noopener noreferrer')
                        .text('查看 ' + providerName + ' 配置说明')
                        .appendTo($link);
                }
                $tip.text('请确认已获取 ' + providerName + ' 的有效账号与 SMTP 授权码。');
            }
        });

        if (currentTab === 'logs' && $('#feimail-smtp-log').length && typeof window.DataTable === 'function') {
            var sec = $('#md-security').data('security') || '';
            dt = new window.DataTable('#feimail-smtp-log', {
                idSrc: 'id',
                rowId: 'id',
                paging: true,
                pagingType: 'full_numbers',
                processing: true,
                serverSide: true,
                scrollX: true,
                ajax: ajaxUrl + '?action=feimail_smtp_get_logs&security=' + encodeURIComponent(sec),
                columns: [
                    { data: 'id', defaultContent: '' },
                    { data: 'to', defaultContent: '' },
                    { data: 'timestamp', defaultContent: '' },
                    { data: 'subject', defaultContent: '' },
                    { data: 'error', defaultContent: '' }
                ],
                order: [[0, 'desc']]
            });

            $('#refresh-logs').on('click', function () {
                if (dt) {
                    dt.ajax.reload();
                }
            });

            $('#clear-logs').on('click', function () {
                var $btn = $(this);
                if ($btn.prop('disabled')) {
                    return;
                }
                $btn.prop('disabled', true);
                $.post(ajaxUrl, { action: 'feimail_smtp_clear_logs', security: sec })
                    .done(function (res) {
                        if (res && res.success) {
                            if (dt) {
                                dt.ajax.reload();
                            }
                            showNotice((res.data && res.data.message) ? res.data.message : '日志已清空。', true);
                        } else {
                            showNotice((res && res.data && res.data.message) ? res.data.message : '清空日志失败。', false);
                        }
                    })
                    .fail(function () {
                        showNotice('清空日志请求失败，请稍后重试。', false);
                    })
                    .always(function () {
                        $btn.prop('disabled', false);
                    });
            });

            $('#save-auto-clear').on('click', function () {
                var $btn = $(this).prop('disabled', true);
                $.post(ajaxUrl, {
                    action: 'feimail_smtp_save_auto_clear',
                    security: sec,
                    days: $('#auto-clear-days').val()
                })
                    .done(function (res) {
                        showNotice((res && res.data && res.data.message) ? res.data.message : '清理周期已保存。', !!(res && res.success));
                    })
                    .fail(function () {
                        showNotice('保存清理周期失败，请稍后重试。', false);
                    })
                    .always(function () {
                        $btn.prop('disabled', false);
                    });
            });
        }
    });
})(jQuery);
