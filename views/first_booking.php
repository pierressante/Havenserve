<?php
// First visit: no reservation exists yet. Included by index.php; uses formStart().
?>
<section class="card">
    <div class="eyebrow">WELCOME</div>
    <h2>Create your first reservation.</h2>
    <p class="muted">Nothing has been saved yet. Enter the stay details; the reservation summary fills in once you save, and then you can pay.</p>
    <?php formStart('create_booking'); ?>
    <div class="fields">
        <label>Guest name<input name="guest_name" maxlength="120" required value="<?= e($_POST['guest_name'] ?? '') ?>"></label>
        <label>Email address<input type="email" name="email" maxlength="190" required value="<?= e($_POST['email'] ?? '') ?>"></label>
    </div>
    <div class="fields">
        <label>Mobile number<input name="mobile" placeholder="09171234567" inputmode="tel" required value="<?= e($_POST['mobile'] ?? '') ?>"></label>
        <label>Room<input name="room" id="room-input" list="room-list" maxlength="120" required placeholder="Choose or type a room" value="<?= e($_POST['room'] ?? '') ?>">
            <datalist id="room-list">
                <?php foreach (room_presets() as $name => $rate): ?><option value="<?= e($name) ?>" data-rate="<?= number_format($rate / 100, 2, '.', '') ?>"><?php endforeach ?>
            </datalist></label>
    </div>
    <div class="fields">
        <label>Check-in date (2:00 PM)<input type="date" name="check_in" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" required value="<?= e($_POST['check_in'] ?? '') ?>"></label>
        <label>Nights<input type="number" name="nights" min="1" max="30" step="1" required value="<?= e($_POST['nights'] ?? '') ?>"></label>
    </div>
    <label>Rate per night (PHP)<input type="number" name="rate" id="rate-input" min="1" step="0.01" required value="<?= e($_POST['rate'] ?? '') ?>"></label>
    <button>Create reservation →</button>
    </form>
</section>
