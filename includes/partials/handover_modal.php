<?php
/** Hand over a ready order from the directory or its card. Included from orders.php and view_order.php; behaviour lives in assets/js/orders.js. */
?>
<div class="modal fade" id="handoverModal" tabindex="-1" aria-labelledby="handoverTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="handoverForm">
            <?php echo csrfField(); ?>
            <input type="hidden" name="order_id">
            <input type="hidden" name="order_version">
            <input type="hidden" name="status" value="Issued">
            <div class="modal-header">
                <h5 class="modal-title" id="handoverTitle"><?= e(__('order_handover')) ?> <span id="handoverNumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(__('close')) ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3"><strong id="handoverClient"></strong><br><span class="text-white-75" id="handoverDevice"></span></p>
                <div class="mb-3">
                    <label class="form-label" for="handoverShipping"><?= e(__('shipping_method')) ?></label>
                    <select name="shipping_method" id="handoverShipping" class="form-select" required>
                        <?php foreach (crmShippingMethods() as $value => $label): ?>
                            <option value="<?= e($value) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <label class="form-label" for="handoverCost"><?= e(__('work_cost')) ?></label>
                <div class="input-group">
                    <input type="number" name="final_cost" id="handoverCost" class="form-control" min="0" step="0.01" inputmode="decimal" aria-describedby="handoverCostHint">
                    <span class="input-group-text"><?= e(get_setting('currency', 'Kč')) ?></span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 mt-2" id="handoverEstimate" hidden>
                    <span class="small"><?= e(__('cost_est')) ?>: <span class="financial-number" id="handoverEstimateValue"></span></span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="handoverUseEstimate"><?= e(__('use_estimate_as_final')) ?></button>
                </div>
                <div class="form-text" id="handoverCostHint" aria-live="polite" data-optional="<?= e(__('order_handover_cost_optional')) ?>" data-required="<?= e(__('order_handover_cost_required')) ?>"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= e(__('cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(__('order_handover_confirm')) ?></button>
            </div>
        </form>
    </div>
</div>
