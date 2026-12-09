<?php
    $timezone = $kirby->option('salinapl.aag-rooms.aag-timezone', 'America/Chicago');
    date_default_timezone_set($timezone);
    $now = time();
    $isLoggedIn = (bool)$kirby->user();
?>

<?php snippet('header-rooms') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/fonts/prompt-master/css/fonts.css') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/fonts/Merriweather-Sans-master/fonts.css') ?>
        <?= css('/media/plugins/salinapl/aag-rooms/css/template/aag-rooms.css') ?>
    <title><?= $page->title() ?> - Current Statuses</title>
<?php if ($page->page_refresh()->bool()): ?>
    <meta http-equiv="refresh" content="<?= (int)$page->refresh_time()->value() ?>">
<?php endif ?>
</head>
<div class="aag-rooms-wrapper" role="main">
    <?php foreach ($site->page('rooms')->children() as $room): ?>
        <?php
            $bookings = $room->bookings()->toStructure()->sortBy('start_date', 'asc');
            $isOccupied = false;
            $isPending = false;
            $statusText = 'Available';
            $currentTitle = null;
            $currentEnd = null;

            foreach ($bookings as $booking) {
                $setupMins    = (int)$booking->setup_time()->or(0)->value();
                $teardownMins = (int)$booking->teardown_time()->or(0)->value();
                $modState = $booking->moderation_state()->value();

                // Calculate actual blocked window including setup and teardown buffers
                $blockedStart = $booking->start_date()->toTimestamp() - ($setupMins * 60);
                $blockedEnd   = $booking->end_date()->toTimestamp() + ($teardownMins * 60);

                if (!$blockedStart || !$blockedEnd) {
                continue;
                }

                // Check if the room is currently occupied (or in setup/teardown)
                if ($now >= $blockedStart && $now < $blockedEnd) {
                    $isOccupied = true;
                    $currentEnd = $blockedEnd;
                    $currentTitle = $booking->title()->value();

                    // If logged into the Panel, replace private reservation ID with contact name
                    if ($isLoggedIn && str_starts_with($currentTitle, 'Private Reservation')) {
                        $contactName  = $booking->contact_name()->value();
                        $currentTitle = "Private Reservation ({$contactName})";
                    }

                    // Check pending status right here while $booking is still the active event!
                    if (trim(strtolower((string)$modState)) === 'pending') {
                        $isPending = true;
                    }
                    // Keep looping to merge any immediate back-to-back bookings
                    continue;
                }

                // If occupied, check if the next booking starts within 15 minutes of the current one ending
                if ($isOccupied && $blockedStart <= ($currentEnd + 900)) {
                    $currentEnd = max($currentEnd, $blockedEnd);
                    continue;
                }

                // If occupied and we found a gap, we now know when the room frees up
                if ($isOccupied) { 

                    break;
                }

                // If NOT occupied, the first upcoming event tells us when it's next booked
                if ($blockedStart > $now) {
                $minsUntil = (int)round(($blockedStart - $now) / 60);
                $nextTime  = date('g:i A', $blockedStart);

                if ($minsUntil < 60) {
                    $statusText = "Available for {$minsUntil} min" . ($minsUntil === 1 ? '' : 's') . " (Next at {$nextTime})";
                } else {
                    $statusText = "Available until {$nextTime}";
                }
                break;
                }
            }

            if ($isOccupied) {
                $minsLeft = (int)round(($currentEnd - $now) / 60);
                $freeTime = date('g:i A', $currentEnd);
                // $statusText = "Occupied until {$freeTime} ({$minsLeft} min" . ($minsLeft === 1 ? '' : 's') . " left)";
                $statusText = "Occupied until {$freeTime}";
            }
        ?>
        <article class="aag-room-card <?= $isOccupied ? 'is-occupied' : 'is-available' ?>">
            <a href="<?= $room->calendar_link()->toUrl() ?>">
                <h1 class="aag-room-title"><?= $room->title() ?><span class="aag-room-status">&nbsp;-&nbsp;<?= esc($statusText) ?></span> </h1>
            <?php if ($isOccupied && $currentTitle): ?>
                <p class="aag-room-event"><?= esc($currentTitle) ?> <?= $isPending ? '<em>(Pending)</em>' : '' ?></p>
            <?php else: ?>
                <p class="aag-room-event"></p>
            <?php endif ?>
                <p class="aag-rescount">Current &amp; Upcoming Reservations Today:&nbsp;<?= $room->bookings()->toStructure()->count() ?></p>
            </a>
        </article>
    <?php endforeach ?>
</div>
