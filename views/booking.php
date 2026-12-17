<?php
// Booking tab: edit the current reservation, start a new transaction, browse saved transactions. Included by index.php; uses $b, $payments, $config, formStart().
$editable = booking_editable($b);
$checkDate = date('Y-m-d', strtotime($b['check_in']));
?>
<section class="card">
    <div class="section-head">
        <div>
            <div class="eyebrow">BOOKING DETAILS</div>
            <h2>Edit your reservation.</h2>
        </div><span class="pill"><?= e(str_replace('_', ' ', $b['status'])) ?></span>
    </div>
    <?php if (!$editable): ?>
        <p class="note">This booking already has a payment or was cancelled, so the details are locked to keep receipts accurate. Start a <strong>new transaction</strong> below to enter different details; this one stays saved.</p>
    <?php else: ?>
        <p class="muted">Change anything below. The total is recalculated with tax and service charge. A promo code is removed when you save, so apply it again afterwards.</p>
    <?php endif ?>
    <?php if ($editable) formStart('booking_update'); else echo '<form onsubmit="return false">'; ?>
    <fieldset <?= $editable ? '' : 'disabled' ?> class="plain">
        <div class="fields">
            <label>Guest name<input name="guest_name" value="<?= e($b['guest_name']) ?>" maxlength="120" required></label>
            <label>Email address<input type="email" name="email" value="<?= e($b['email']) ?>" maxlength="190" required></label>
        </div>
        <div class="fields">
            <label>Mobile number<input name="mobile" value="<?= e($b['mobile']) ?>" placeholder="09171234567" inputmode="tel" required></label>
            <label>Room<input name="room" id="room-input" list="room-list" value="<?= e($b['room']) ?>" maxlength="120" required>
                <datalist id="room-list">
                    <?php foreach (room_presets() as $name => $rate): ?><option value="<?= e($name) ?>" data-rate="<?= number_format($rate / 100, 2, '.', '') ?>"><?php endforeach ?>
                </datalist></label>
        </div>
        <div class="fields">
            <label>Check-in date (2:00 PM)<input type="date" name="check_in" value="<?= e($checkDate) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" required></label>
            <label>Nights<input type="number" name="nights" min="1" max="30" step="1" value="<?= (int) $b['nights'] ?>" required></label>
        </div>
        <label>Rate per night (PHP)<input type="number" name="rate" id="rate-input" min="1" step="0.01" value="<?= number_format($b['rate'] / 100, 2, '.', '') ?>" required></label>
    </fieldset>
    <?php if ($editable): ?><button>Save booking changes</button><?php endif ?>
    </form>
    <p class="note">Check-out is calculated automatically (12:00 PM on the last day). Current total: <strong><?= money($b['total']) ?></strong>.</p>
</section>

<section class="card compact">
    <div class="eyebrow">ANOTHER TRANSACTION</div>
    <h3>Start a new transaction</h3>
    <p class="muted">Your current transaction and everything in it (payments, receipts, refunds, notifications) stays saved in the database. This adds a fresh booking that is ready to be edited and paid.</p>
    <?php if (booking_untouched($b)): ?>
        <p class="note">This booking has no payment yet, so edit it above and pay. You can start another one after the first payment attempt.</p>
    <?php else: ?>
        <?php formStart('new_transaction'); ?>
        <label>Start from
            <select name="mode">
                <option value="same">Same guest, room and rate as this booking</option>
                <option value="defaults">The sample booking (Alex Morgan · Garden Suite)</option>
            </select></label>
        <button class="brown">Start new transaction</button>
        </form>
    <?php endif ?>
</section>

<section class="card">
    <div class="eyebrow">SAVED TRANSACTIONS</div>
    <h3>History</h3>
    <?php foreach (booking_list() as $row): $active = (int) $row['id'] === (int) $b['id']; ?>
        <article class="transaction">
            <div><span class="pill <?= $row['status'] === 'cancelled' ? 'warning' : '' ?>"><?= e(str_replace('_', ' ', $row['status'])) ?></span>
                <h3><?= e($row['reference']) ?> · <?= e($row['guest_name']) ?></h3>
                <p><?= e($row['room']) ?> · <?= e(date('M d, Y', strtotime($row['check_in']))) ?> · <?= (int) $row['nights'] ?> night<?= (int) $row['nights'] === 1 ? '' : 's' ?></p>
                <small>Total <?= money($row['total']) ?> · Paid <?= money($row['paid']) ?> · <?= (int) $row['payment_count'] ?> payment record<?= (int) $row['payment_count'] === 1 ? '' : 's' ?></small>
            </div>
            <?php if ($active): ?><span class="pill">Current</span>
            <?php else: formStart('open_booking'); ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button class="secondary">Open</button></form><?php endif ?>
        </article>
    <?php endforeach ?>
</section>
