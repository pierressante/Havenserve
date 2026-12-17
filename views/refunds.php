<?php
// Refunds tab (3.6). Included by index.php; uses $b, $refund, $config, formStart().
$policy = refund_policy();
$q = refund_quote((int) $b['paid'], $b['check_in']);
$flow = ['requested' => 'Requested', 'reviewing' => 'Under review', 'processing' => 'Processing', 'refunded' => 'Refunded'];
?>
<section class="card">
    <div class="eyebrow">CANCELLATIONS & REFUNDS</div>
    <h2>Plans change. We understand.</h2>
    <p class="muted">Refunds follow our cancellation policy and are calculated from what you have paid.</p>

    <?php if ($refund): ?>
        <?php $events = refund_history((int) $refund['id']); $rejected = $refund['status'] === 'rejected'; $reached = array_search($refund['status'], array_keys($flow), true); ?>
        <div class="section-head">
            <div>
                <h3><?= e($refund['reference']) ?></h3>
                <small class="muted">Requested <?= e($refund['created_at']) ?></small>
            </div>
            <span class="pill <?= $rejected ? 'warning' : '' ?>"><?= e($refund['status']) ?></span>
        </div>
        <ol class="rf-steps" aria-label="Refund progress">
            <?php foreach ($flow as $key => $label):
                $i = array_search($key, array_keys($flow), true);
                $cls = $rejected ? ($i === 0 ? 'done' : '') : ($reached !== false && $i < $reached ? 'done' : ($i === $reached ? 'now' : '')); ?>
                <li class="<?= $cls ?>"><span></span><?= e($label) ?></li>
            <?php endforeach ?>
            <?php if ($rejected): ?><li class="now bad"><span></span>Declined</li><?php endif ?>
        </ol>
        <dl class="rf-kv">
            <div><dt>Amount paid</dt><dd><?= money($refund['amount'] + $refund['fee']) ?></dd></div>
            <div><dt>Non-refundable portion</dt><dd>− <?= money($refund['fee']) ?></dd></div>
            <div class="total"><dt>Refund amount</dt><dd><?= money($refund['amount']) ?></dd></div>
        </dl>
        <p class="note"><strong>Your reason:</strong> <?= e($refund['reason']) ?></p>
        <h3>Status history</h3>
        <?php foreach (array_reverse($events) as $ev): ?>
            <article class="notification"><span class="dot"></span>
                <div>
                    <h3><?= e(ucfirst($ev['status'])) ?></h3>
                    <?php if ($ev['note']): ?><p><?= e($ev['note']) ?></p><?php endif ?>
                    <small><?= e($ev['created_at']) ?> · <?= e($ev['actor']) ?></small>
                </div>
            </article>
        <?php endforeach ?>
        <?php if ($config['demo_mode']): ?><p class="note">Demo mode: refunds are tracked only. No provider funds are moved.</p><?php endif ?>

    <?php elseif ($b['status'] === 'cancelled'): ?>
        <div class="empty"><span>✓</span><h3>Reservation cancelled</h3><p>No payment was recorded, so there is nothing to refund.</p></div>

    <?php elseif (strtotime($b['check_in']) <= time()): ?>
        <div class="empty"><h3>Check-in has started</h3><p>This reservation can no longer be cancelled online. Please contact the hotel.</p></div>

    <?php else: ?>
        <div class="divider"></div>
        <h3>If you cancel now</h3>
        <dl class="rf-kv">
            <div><dt>Amount paid so far</dt><dd><?= money($q['paid']) ?></dd></div>
            <div><dt>Time until check-in</dt><dd><?= $q['hours'] >= 48 ? floor($q['hours'] / 24) . ' days ' . floor(fmod($q['hours'], 24)) . ' hrs' : floor($q['hours']) . ' hrs' ?></dd></div>
            <div><dt>Refund rate applied</dt><dd><?= $q['percent'] ?>%</dd></div>
            <div><dt>Non-refundable portion</dt><dd>− <?= money($q['fee']) ?></dd></div>
            <div class="total"><dt>Estimated refund</dt><dd><?= money($q['amount']) ?></dd></div>
        </dl>
        <p class="note">Policy: <?= 100 ?>% refund at least <?= $policy['full_hours'] ?> hours before arrival · <?= $policy['partial_percent'] ?>% from <?= $policy['partial_hours'] ?> to <?= $policy['full_hours'] ?> hours · no refund inside <?= $policy['partial_hours'] ?> hours. The amount is recalculated when you confirm.</p>
        <?php formStart('refund_request'); ?>
        <input type="hidden" name="quoted" value="<?= (int) $q['amount'] ?>">
        <label>Reason for cancelling<textarea name="reason" maxlength="1000" required placeholder="Tell us briefly what changed"></textarea></label>
        <label class="check"><input type="checkbox" name="confirm_cancel" value="1" required> I understand this cancels my reservation immediately and cannot be undone.</label>
        <button class="brown">Cancel reservation<?= $q['paid'] > 0 ? ' & request ' . money($q['amount']) . ' refund' : '' ?></button>
        </form>
    <?php endif ?>
</section>
