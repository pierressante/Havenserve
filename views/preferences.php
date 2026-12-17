<?php
// Notification preferences card (3.7). Included by index.php; uses $b and formStart().
$on = explode(',', (string) $b['channels']);
?>
<section class="card compact prefs">
    <div class="eyebrow">YOUR PREFERENCES</div>
    <h3>How should we reach you?</h3>
    <?php formStart('prefs'); ?>
    <label class="check"><input type="checkbox" checked disabled> <span>In-app notifications<small>Always on</small></span></label>
    <?php foreach (DELIVERY_CHANNELS as $ch => $label): ?>
        <label class="check"><input type="checkbox" name="ch_<?= $ch ?>" value="1" <?= in_array($ch, $on, true) ? 'checked' : '' ?>> <span><?= e($label) ?><?= $ch === 'email' ? '<small>' . e($b['email']) . '</small>' : ($ch === 'sms' ? '<small>' . e($b['mobile']) . '</small>' : '') ?></span></label>
    <?php endforeach ?>
    <label class="check"><input type="checkbox" name="promotional" value="1" <?= $b['promotional'] ? 'checked' : '' ?>> <span>Occasional offers and news<small>Promos and updates, only now and then</small></span></label>
    <button class="secondary">Save preferences</button>
    </form>
    <p class="note">Booking, payment, refund and arrival messages are always sent in-app. Email, SMS and push follow the channels you choose.</p>
</section>
