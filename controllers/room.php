<?php

    // Define functions
    if (!function_exists('buildEventsArray')) {
        function buildEventsArray($page, $isLoggedIn = false): array
        {
            $eventsArray = [];

            // Convert the synced bookings structure into standard array format
            foreach ($page->bookings()->toStructure() as $booking) {
                $title = $booking->title()->value();
                $modState = $booking->moderation_state()->value();

                // Swap private title if logged into the Panel
                if ($isLoggedIn && str_starts_with($title, 'Private Reservation')) {
                    $contactName = $booking->contact_name()->value();
                    $title = "Private Reservation ({$contactName})";
                }

                // Append (Pending) to the title if this specific booking is pending
                if (trim(strtolower((string)$modState)) === 'pending') {
                    $title .= ' (Pending)';
                }

                $eventsArray[] = [
                    'id'               => $booking->content()->get('id')->value(),
                    'title'            => $title,
                    'setup_time'       => (int)$booking->setup_time()->or(0)->value(),
                    'start_date'       => $booking->start_date()->value(),
                    'end_date'         => $booking->end_date()->value(),
                    'teardown_time'    => (int)$booking->teardown_time()->or(0)->value(),
                    'moderation_state' => $modState,
                ];
            }

            // Pull in the parent page closing times
            $regularHours = (array)$page->parent()->hours()->yaml();
            $closeMessage = (string)$page->parent()->closemessage();

            $today     = new DateTime();
            $tomorrow  = (clone $today)->modify('+1 day');
            $todayName = $today->format('l');

            $closeTime = $today->format('Y-m-d') . ' 23:00';
            $openTime  = $tomorrow->format('Y-m-d') . ' 08:00'; // Fixed: defaulted to tomorrow

            // Regular hours
            if (!empty($regularHours)) {
                $idx = array_search($todayName, array_column($regularHours, 'day'));
                if ($idx !== false) {
                    $todayRow = $regularHours[$idx];
                    $nextRow  = $regularHours[($idx + 1) % count($regularHours)];

                    $closeTime = $today->format('Y-m-d') . ' ' . $todayRow['close'];
                    $openTime  = $tomorrow->format('Y-m-d') . ' ' . $nextRow['open'];
                }
            }

            // Override Regular hours
            $orHours = (array)$page->parent()->holiday_hours()->yaml();

            foreach ($orHours as $row) {
                if (empty($row['close_datetime'])) {
                    continue;
                }

                // Parse the combined datetime string (e.g., "2026-12-24 17:00:00")
                $overrideDt = new DateTime($row['close_datetime']);

                if ($overrideDt->format('Y-m-d') === $today->format('Y-m-d')) {
                    $closeTime = $overrideDt->format('Y-m-d H:i');
                    break;
                }
            }

            // Append the closing event on load
            $eventsArray[] = [
                'title'            => trim((string)$closeMessage) ?: 'Closed',
                'setup_time'       => 0,
                'start_date'       => $closeTime,
                'end_date'         => $openTime,
                'teardown_time'    => 0,
                'moderation_state' => 'approved',
                'is_closing'       => true,
            ];

            return $eventsArray;
        }
    }

    if (!function_exists('getRoomAvailabilityStatus')) {
        function buildRoomStatus(array $eventsArray, ?int $now = null): array 
        {
            $now = $now ?? time();

            // Sort events chronologically by their effective start time (including setup)
            usort($eventsArray, function ($a, $b) {
                $startA = strtotime($a['start_date']) - ((int)($a['setup_time'] ?? 0) * 60);
                $startB = strtotime($b['start_date']) - ((int)($b['setup_time'] ?? 0) * 60);
                return $startA <=> $startB;
            });

            $isOccupied   = false;
            $statusText   = 'Available';
            $currentTitle = null;
            $currentEnd   = null;

            foreach ($eventsArray as $event) {
                $setupMins    = (int)($event['setup_time'] ?? 0);
                $teardownMins = (int)($event['teardown_time'] ?? 0);
                $modState     = $event['moderation_state'] ?? '';

                $rawStart = strtotime($event['start_date'] ?? '');
                $rawEnd   = strtotime($event['end_date'] ?? '');

                if (!$rawStart || !$rawEnd) {
                    continue;
                }

                // Calculate actual blocked window including setup and teardown buffers
                $blockedStart = $rawStart - ($setupMins * 60);
                $blockedEnd   = $rawEnd + ($teardownMins * 60);

                // Check if the room is currently occupied
                if ($now >= $blockedStart && $now < $blockedEnd) {
                    $isOccupied   = true;
                    $currentEnd   = max((int)$currentEnd, $blockedEnd);
                    
                    // Keep looping to merge any immediate back-to-back events
                    continue;
                }

                // If occupied, check if the next event starts within 15 minutes (900s) of the current one ending
                if ($isOccupied && $blockedStart <= ($currentEnd + 900)) {
                    $currentEnd = max($currentEnd, $blockedEnd);
                    continue;
                }

                // If occupied and there's a gap > 15 mins, we know when the room frees up
                if ($isOccupied) {
                    break;
                }

                // If NOT occupied, the first upcoming event (or closing time) tells us when it's next blocked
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
                $freeTime   = date('g:i A', $currentEnd);
                $statusText = "Occupied until {$freeTime}";
            }

            return [
                'isOccupied'   => $isOccupied,
                'statusText'   => $statusText,
                'currentEnd'   => $currentEnd,
            ];
        }
    }

    // Execute above inside Kirby controller
    return function($page, $kirby) {
        // Check if user is logged in to panel
        $isLoggedIn = $kirby->user() !== null;

        // Build the events array
        $eventsArray = buildEventsArray($page, $isLoggedIn);

        // Pass array output into status/gap checker function
        $roomStatus = buildRoomStatus($eventsArray);

        return [
            'eventsArray' => $eventsArray,
            'isOccupied' => $roomStatus['isOccupied'],
            'statusText'  => $roomStatus['statusText'],
        ];
    };

?>