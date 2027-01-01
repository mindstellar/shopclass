<?php

use mindstellar\upgrade\BuildInfo;
use mindstellar\upgrade\Osclass;

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

$updateJson    = osc_update_core_json();
$isAvailable   = false;
$remoteVersion = '';
// A newer release that needs this site on a newer version first.
$waiting = osc_update_check_state('core')['waiting'] ?? null;
$waiting = is_array($waiting) && !empty($waiting['version']) && !empty($waiting['from']) ? $waiting : null;
// The newer X.Y lines, offered below the update; one with a 'from' needs that version first.
$newerLines = array();
if (!empty($updateJson)) {
    $updateInfo     = json_decode($updateJson, true);
    $osclassUpgrade = new Osclass($updateInfo);
    $isAvailable    = $osclassUpgrade->isUpgradable();
    $remoteVersion  = (string) $osclassUpgrade->getNewVersion();
    $newerLines     = Osclass::newerLines($updateInfo);
}
$openVersions = array_column(array_filter($newerLines, static fn (array $next): bool => $next['from'] === ''), 'version');
$selfUpdateOff = osc_self_update_disabled();
// Only a version that is still on offer starts; else the page shows today's offer again.
$confirmed     = Params::getParamString('version');
$running       = !$selfUpdateOff && $isAvailable && __get('upgrade_start') === true
    && $confirmed !== '' && in_array($confirmed, array($remoteVersion, ...$openVersions), true);
if ($running) {
    $remoteVersion = $confirmed;
}

// The run itself after confirm, the release notes before it, and a fresh version check when
// nothing is waiting.
osc_add_hook('admin_footer', static function () use ($selfUpdateOff, $isAvailable, $remoteVersion, $running) {
    if ($selfUpdateOff) {
        return;
    }
    $strings = array(
        'upgraded'  => sprintf(__('Shopclass is upgraded to %s.'), $remoteVersion),
        'failed'    => __('The upgrade failed.'),
        'noReply'   => __('The upgrade did not report back. Reload the page to check which version you have.'),
        'notes'     => __('Check release notes'),
        'notesUrl'  => osc_admin_base_url(true) . '?page=tools&action=version',
    );
    ?>
    <script>
        (function () {
            var steps = document.getElementById('steps');
            var t = <?php echo json_encode($strings); ?>;

            // The same markup osc_admin_verdict() prints, built here for the result of the run.
            var verdict = function (tone, text, action) {
                var box = document.createElement('div');
                box.className = 'callout-' + tone + ' callout-block osc-verdict';
                box.setAttribute('role', tone === 'success' ? 'status' : 'alert');
                var list = document.createElement('ul');
                list.className = 'osc-verdict-list';
                var line = document.createElement('li');
                line.className = 'osc-verdict-line';
                var span = document.createElement('span');
                span.className = 'osc-verdict-text';
                span.textContent = text;
                line.appendChild(span);
                if (action) {
                    var link = document.createElement('a');
                    link.className = 'btn btn-sm btn-secondary';
                    link.href = action.url;
                    link.textContent = action.label;
                    line.appendChild(link);
                }
                list.appendChild(line);
                box.appendChild(list);
                return box;
            };
            var report = function (box, message) {
                steps.replaceChildren(box);
                if (message) {
                    var more = document.createElement('p');
                    more.className = 'upgrade-tool-message';
                    more.textContent = message;
                    steps.appendChild(more);
                }
            };

            <?php if ($running) { ?>
            fetch(<?php echo json_encode(osc_admin_base_url(true) . '?page=ajax&action=upgrade&version=' . rawurlencode($remoteVersion) . '&' . osc_csrf_token_url()); ?>, {credentials: 'same-origin'})
                .then(function (response) {
                    return response.json().catch(function () {
                        return null;
                    });
                })
                .then(function (json) {
                    // A fatal error or a timeout mid-run answers with something other than JSON.
                    if (!json || typeof json !== 'object') {
                        report(verdict('warning', t.noReply));
                    } else if (json.error == 0 && typeof json.next === 'string') {
                        // The database step runs on its own page, in a request that loads the new files.
                        report(verdict('success', json.message));
                        window.location.assign(json.next);
                    } else if (json.error == 0) {
                        report(verdict('success', t.upgraded, {label: t.notes, url: t.notesUrl}));
                    } else {
                        report(verdict('danger', t.failed), json.message);
                    }
                })
                .catch(function () {
                    report(verdict('warning', t.noReply));
                });
            <?php } elseif ($isAvailable) { ?>
            var notes = document.getElementById('upgrade-release-notes');
            fetch(<?php echo json_encode('https://api.github.com/repos/mindstellar/Shopclass/releases/tags/' . rawurlencode($remoteVersion)); ?>)
                .then(function (response) {
                    return response.ok ? response.json() : null;
                })
                .then(function (json) {
                    if (!notes || !json || typeof json.body !== 'string' || json.body.trim() === '') {
                        return;
                    }
                    // Built as elements, never as HTML: paragraphs, bullets, headings, bold, code and project links.
                    var inline = function (parent, text) {
                        var re = /\*\*([^*]+)\*\*|`([^`]+)`|(https:\/\/github\.com\/mindstellar\/[^\s<>"'`)]*[^\s<>"'`).,;:!?])/g;
                        var last = 0;
                        var m;
                        while ((m = re.exec(text)) !== null) {
                            parent.appendChild(document.createTextNode(text.slice(last, m.index)));
                            var el;
                            if (m[1] !== undefined) {
                                el = document.createElement('strong');
                                el.textContent = m[1];
                            } else if (m[2] !== undefined) {
                                el = document.createElement('code');
                                el.textContent = m[2];
                            } else {
                                el = document.createElement('a');
                                el.href = m[3];
                                el.rel = 'noopener';
                                el.target = '_blank';
                                el.textContent = m[3];
                            }
                            parent.appendChild(el);
                            last = re.lastIndex;
                        }
                        parent.appendChild(document.createTextNode(text.slice(last)));
                    };
                    var list = null;
                    var block = null;
                    var started = false;
                    var close = function () {
                        if (!block) {
                            return;
                        }
                        var el = document.createElement(block.tag);
                        inline(el, block.parts.join(' '));
                        (block.tag === 'li' ? list : notes).appendChild(el);
                        block = null;
                        started = true;
                    };
                    json.body.replace(/\r\n?/g, '\n').split('\n').forEach(function (raw) {
                        var line = raw.trim();
                        if (line === '') {
                            close();
                            return;
                        }
                        var heading = line.match(/^(#{1,6})\s+(.*)$/);
                        if (heading) {
                            close();
                            list = null;
                            // The section title already names the release.
                            if (heading[1].length > 2 || started) {
                                block = {tag: 'h4', parts: [heading[2]]};
                                close();
                            }
                            return;
                        }
                        var bullet = line.match(/^[-*]\s+(.*)$/);
                        if (bullet) {
                            close();
                            if (!list) {
                                list = document.createElement('ul');
                                notes.appendChild(list);
                                started = true;
                            }
                            block = {tag: 'li', parts: [bullet[1]]};
                            return;
                        }
                        if (block && (block.tag === 'p' || /^\s/.test(raw))) {
                            block.parts.push(line);
                            return;
                        }
                        close();
                        list = null;
                        block = {tag: 'p', parts: [line]};
                    });
                    close();
                    notes.hidden = false;
                })
                .catch(function () {
                });
            <?php } else { ?>
            fetch(<?php echo json_encode(osc_admin_base_url(true) . '?page=ajax&action=check_version'); ?>, {credentials: 'include'})
                .catch(function () {
                });
            <?php } ?>
        })();
    </script>
    <?php
});

/**
 * Filter callback for `render-wrapper`: the CSS class the page wrapper renders with.
 *
 * @return string
 */
function render_offset()
{
    return 'row-offset';
}

osc_admin_page(array(
    'section' => __('Tools'),
    'heading' => __('Upgrade Shopclass'),
    'title'   => __('Upgrade'),
    'help'    => __("Check to see if you're using the latest version of Shopclass. If you're not, "
                    . 'the system will let you know so you can update and use the newest features.'),
));

osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(array('class' => 'upgrade-tool')); ?>
        <p class="form-intro">
            <?php
            if ($selfUpdateOff) {
                _e('This site runs from a container image. It is updated by deploying a newer image, not from this screen.');
            } else {
                printf(
                    osc_esc_html(__('Your Shopclass installation can be auto-upgraded. %1$s: the database and oc-content. You can also upgrade Shopclass manually, more information in the %2$s.')),
                    '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=tools&action=backup') . '">' . osc_esc_html(__('Back up first')) . '</a>',
                    '<a href="' . osc_esc_html(\mindstellar\utility\ProjectLinks::DOCS) . '">' . osc_esc_html(__('Documentation')) . '</a>'
                );
            }
            ?>
        </p>
        <div id="steps_div">
            <div id="steps">
                <?php if (BuildInfo::isEdge()) {
                    osc_admin_verdict(array(array(
                        'tone' => 'info',
                        'text' => __('This is an edge build. Update it by pulling the :edge image.'),
                    )));
                } elseif ($selfUpdateOff) {
                    osc_admin_verdict(array(array(
                        'tone' => 'info',
                        'text' => __('This installation runs from a container image. Update by deploying a newer image tag; the database is migrated automatically when the container starts.')
                            . ' ' . BuildInfo::imageUpdateText((string) osc_get_preference('version'), $isAvailable ? $remoteVersion : '')
                            . ($openVersions === array() ? '' : ' ' . sprintf(__('Shopclass %s is a bigger upgrade with new features. Check your themes and plugins first.'), $openVersions[0])),
                    )));
                } elseif (!$isAvailable && $waiting !== null) {
                    osc_admin_verdict(array(array(
                        'tone' => 'info',
                        'text' => sprintf(__('Shopclass %1$s needs version %2$s or newer first. You have %3$s.'), $waiting['version'], $waiting['from'], osc_get_preference('version')),
                    )));
                } elseif (!$isAvailable) {
                    osc_admin_verdict(array(), sprintf(__('Shopclass is up to date. You have version %s.'), osc_get_preference('version')));
                } elseif ($running) { ?>
                    <div class="upgrade-running" role="status">
                        <span class="spinner-border upgrade-running-spinner" aria-hidden="true"></span>
                        <div>
                            <p class="upgrade-running-line"><?php echo osc_esc_html(sprintf(__('Upgrading Shopclass to %s.'), $remoteVersion)); ?></p>
                            <p class="upgrade-running-note"><?php _e('This can take a few minutes. Keep this page open.'); ?></p>
                        </div>
                    </div>
                <?php } else {
                    $have   = (string) osc_get_preference('version');
                    $advice = static fn (string $version): string => sprintf((int) $version === (int) $have
                        ? __('%s brings new features. Check your themes and plugins first.')
                        : __('%s is a big change. Old plugins can stop working, so test them first.'), $version);
                    $first  = Osclass::newMinor($have, $remoteVersion)
                        ? sprintf(__('You have %s.'), $have) . ' ' . $advice($remoteVersion)
                        : sprintf(preg_match('/[a-z]/i', $have) === 1
                            ? __('You have %s, a test version. This is a newer release of it.')
                            : __('You have %s. This brings fixes for your version.'), $have);
                    $dialogs = array('upgrade-dialog' => $remoteVersion);
                    $row     = static function (string $version, string $title, string $note, string $dialogId, string $variant = 'secondary'): void { ?>
                        <div class="upgrade-pick-row">
                            <div class="upgrade-pick-main">
                                <p class="upgrade-pick-title"><?php echo osc_esc_html($title); ?></p>
                                <p class="upgrade-pick-note"><?php echo osc_esc_html($note); ?></p>
                                <a href="<?php echo osc_esc_html(\mindstellar\utility\ProjectLinks::RELEASES . '/tag/' . rawurlencode($version)); ?>" target="_blank" rel="noopener"><?php echo osc_esc_html(sprintf(__("What's new in %s"), $version)); ?></a>
                            </div>
                            <?php if ($dialogId !== '') {
                                osc_admin_action_button(array(
                                    'label'   => sprintf(__('Upgrade to %s'), $version),
                                    'variant' => $variant,
                                    'attrs'   => array('data-osc-dialog-open' => '#' . $dialogId),
                                ));
                            } ?>
                        </div>
                    <?php }; ?>
                    <div class="upgrade-pick">
                        <?php $row($remoteVersion, sprintf(__('Shopclass %s is ready'), $remoteVersion), $first, 'upgrade-dialog', 'primary');
                        if ($newerLines !== array()) { ?>
                            <details>
                                <summary><?php echo osc_esc_html(__('Newer versions')) . ' ' . osc_admin_count(count($newerLines)); ?></summary>
                                <?php foreach ($newerLines as $i => $next) {
                                    $dialogId = $next['from'] === '' ? 'upgrade-dialog-' . $i : '';
                                    if ($dialogId !== '') {
                                        $dialogs[$dialogId] = $next['version'];
                                    }
                                    $row(
                                        $next['version'],
                                        'Shopclass ' . $next['version'],
                                        $dialogId !== '' ? $advice($next['version']) : sprintf(__('It needs version %s or newer first.'), $next['from']),
                                        $dialogId
                                    );
                                } ?>
                            </details>
                        <?php } ?>
                    </div>
                    <?php
                    foreach ($dialogs as $dialogId => $toVersion) {
                        osc_admin_confirm_dialog(array(
                            'id'        => $dialogId,
                            'tone'      => 'plain',
                            'method'    => 'post',
                            'url'       => osc_admin_base_url(true) . '?page=tools&action=upgrade',
                            'fields'    => array('confirm' => 'true', 'version' => $toVersion),
                            'title'     => sprintf(__('Upgrade Shopclass to %s?'), $toVersion),
                            'text'      => __('The Shopclass files are replaced with the new version, and any change made to core files is lost. Visitors see a maintenance page for a few minutes while it runs.'),
                            'body_html' => '<p class="osc-dialog-text">' . sprintf(
                                osc_esc_html(__('Back up first: %s.')),
                                '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=tools&action=backup') . '">'
                                . osc_esc_html(__('Tools > Backup and restore')) . '</a>'
                            ) . '</p>',
                            'confirm'   => sprintf(__('Upgrade to %s'), $toVersion),
                        ));
                    } ?>
                    <?php osc_admin_section(sprintf(__("What's new in %s"), $remoteVersion), array(
                        'class' => 'upgrade-tool-notes',
                        'id'    => 'upgrade-release-notes',
                        'attrs' => array('hidden' => 'hidden'),
                    ));
                    osc_admin_section_close(); ?>
                <?php } ?>
            </div>
        </div>
<?php osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>
