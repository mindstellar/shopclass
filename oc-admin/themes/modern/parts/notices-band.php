<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}

use mindstellar\admin\AdminNoticeView;

// Critical notices, shown above the page on every admin screen. They cannot be hidden.
foreach (osc_admin_notices()->critical() as $oscBandNotice) {
    /** @var \mindstellar\admin\AdminNotice $oscBandNotice */
    $oscBandTitle = $oscBandNotice->title !== '' ? $oscBandNotice->title : $oscBandNotice->text;
    $oscBandMore  = $oscBandNotice->title !== '' ? $oscBandNotice->text : '';
    ?>
<div class="osc-notice-band-row" role="alert" data-osc-notice="<?php echo osc_esc_html($oscBandNotice->id); ?>">
    <i class="bi bi-exclamation-octagon-fill osc-notice-mark" aria-hidden="true"></i>
    <p class="osc-notice-band-text">
        <strong><?php echo osc_esc_html($oscBandTitle); ?></strong>
        <?php if ($oscBandMore !== '') { ?><span><?php echo osc_esc_html($oscBandMore); ?></span><?php } ?>
    </p>
    <span class="osc-notice-links"><?php echo AdminNoticeView::actions($oscBandNotice, false); ?></span>
</div>
<?php } ?>
