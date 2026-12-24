<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

osc_admin_page(array(
    'section' => __('Settings'),
    'heading' => __('Manage Languages'),
    'title'   => __('Languages'),
    'docs'    => 'use/languages/',
    'help'    => __("Add, edit or delete the language in which your ShopClass is displayed, "
                    . "both the part that's viewable by users and the admin panel."),
    'actions' => array(
        array(
            'icon'  => 'bi-plus-circle-fill',
            'url'   => osc_admin_base_url(true) . '?page=languages&amp;action=add',
            'title' => __('Upload language'),
        ),
        array(
            'icon'    => 'bi-arrow-down-circle-fill',
            'url'     => '#',
            'onclick' => 'languageModal()',
            'title'   => __('Download language'),
        ),
    ),
));

/**
 * Registered on `admin_header` for the language list; it emits nothing.
 *
 * @return void
 */
function customHead()
{
    ?>
    <?php
}

osc_add_hook('admin_header', 'customHead', 10);

$iDisplayLength = __get('iDisplayLength');
$aData          = __get('aLanguages');

osc_current_admin_theme_path('parts/header.php');
?>
<?php osc_admin_body_open(array('class' => 'relative')); ?>
    <form id="datatablesForm" action="<?php echo osc_admin_base_url(true); ?>" method="post" data-dialog-open="false">
        <input type="hidden" name="page" value="languages" />
        <?php osc_admin_bulk_actions(array('options' => __get('bulk_options'))); ?>
        <?php
        $keys = array('bulkactions', 'name', 'short-name', 'prefix', 'description', 'enabled-website', 'enabled-backend');
        osc_admin_data_table(array(
            'aColumns' => array_combine($keys, array(
                \mindstellar\admin\ui\Form::bulkHeader(),
                __('Name'),
                __('Short name'),
                __('URL prefix'),
                __('Description'),
                __('Enabled (website)'),
                __('Enabled (oc-admin)'),
            )),
            'records'  => $aData['records'] ?? array(),
            'aRows'    => array_map(static fn ($row) => array_combine($keys, $row), $aData['aaData']),
        ), array(
            'fold' => array('into' => 'name', 'columns' => array('short-name' => 1, 'description' => 1)),
            'empty' => array(
                'title'  => __('No languages yet'),
                'text'   => __('Import a language from the catalog or upload a package to add one.'),
                'action' => array(
                    'label'   => __('Upload language'),
                    'url'     => osc_admin_base_url(true) . '?page=languages&amp;action=add',
                    'variant' => 'primary',
                ),
            ),
        ));
        ?>
    </form>
<?php osc_admin_body_close(); ?>

<?php osc_admin_pagination($aData); ?>
<dialog id="languageModal" class="osc-dialog">
    <form method="post" action="<?php echo osc_admin_base_url(true); ?>">
        <input type="hidden" name="page" value="languages" />
        <input type="hidden" name="action" value="import_locations" />
        <div class="osc-dialog-body">
            <p class="osc-dialog-title"><?php _e('Import a language'); ?>:</p>
            <p class="osc-dialog-text"><?php _e("Import a language from our database. " . "Already imported languages aren't shown."); ?></p>
            <div class="osc-field">
                <label><?php _e('Import a language'); ?>:</label>
                <select class="form-select-sm form-select" name="language" required>
                    <option value=""><?php _e('Select an option'); ?>
                </select>
                <p class="text-danger"></p>
            </div>
        </div>
        <div class="osc-dialog-actions">
            <button type="button" class="btn btn-dim btn-sm" data-osc-dialog-close><?php _e('Cancel'); ?></button>
            <button type="submit" class="btn btn-primary btn-sm"><?php echo osc_esc_html(__('Import')); ?></button>
        </div>
    </form>
</dialog>
<?php osc_admin_confirm_dialog(array(
    'id'         => 'deleteModal',
    'method'     => 'post',
    'fields'     => array('page' => 'languages', 'action' => 'delete', 'id[]' => ''),
    'title'      => __('Delete language'),
    'text'       => __('The site falls back to the default language for any content that relied on this one.'),
    'confirm'    => __('Delete'),
    'confirm_id' => 'deleteSubmit',
)); ?>
<?php osc_admin_bulk_confirm_dialog(array('empty' => __('No language selected.'))); ?>
<script>
    var aExistingLanguages = <?php echo json_encode(OSCLocale::getInstance()->listAll(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var localeImportUrl = '<?php echo osc_esc_js(osc_admin_base_url(true) . '?page=languages&action=published') ?>';
    let languageOptionsSet = false;
    // shift locale code as array key
    for (let i = 0; i < aExistingLanguages.length; i++) {
        aExistingLanguages[aExistingLanguages[i].pk_c_code] = aExistingLanguages[i];
        delete aExistingLanguages[i];
    }
    // function to compare to version
    function compareVersion(a, b) {
        var aParts = a.split('.');
        var bParts = b.split('.');
        for (var i = 0; i < aParts.length; i++) {
            if (aParts[i] > bParts[i]) return 1;
            if (aParts[i] < bParts[i]) return -1;
        }
        return 0;
    }

    function languageModal() {
        var importSelect;
        document.getElementById("languageModal").showModal();
        importSelect = document.querySelector("#languageModal select");

        if (languageOptionsSet === false) {
            fetch(localeImportUrl).then(response => {
                if (response.ok) {
                    return response.json();
                }
            }).then(locales => {
                var localeCodes;
                var opt;
                // add to select options
                locales.forEach(locale => {
                    let isUpdated
                    // check if locale is not already in the existing languages list, if it has same or higher version, don't add it
                    if (aExistingLanguages[locale.locale_code] === undefined || (isUpdated = compareVersion(locale.version, aExistingLanguages[locale.locale_code].s_version) > 0)) {
                        opt = document.createElement('option');
                        opt.value = locale.locale_code;
                        opt.textContent = locale.name;
                        if(isUpdated) {
                            opt.textContent += ' (<?php echo osc_esc_js(__('Updated')); ?>)';
                        }
                        if (locale.blocked) {
                            opt.disabled = true;
                            opt.textContent += ' — ' + locale.reason;
                        }
                        importSelect.appendChild(opt);
                    }
                });
                languageOptionsSet = true;
            }).catch(error => {
                document.querySelector("#languageModal .text-danger").textContent = '<?php echo osc_esc_js(__('No official languages available.')); ?> ' + error;
            });
        }
        return false;
    }

    function delete_dialog(id) {
        var deleteModal = document.getElementById("deleteModal");
        var input = deleteModal.querySelector("input[name='id[]'], input[name='id']");
        if (input) { input.value = id; }
        deleteModal.showModal();
        return false;
    }
</script>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>