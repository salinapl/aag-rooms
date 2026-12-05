<?php

return function($page) {
    
    function buildEventsArray($page, $isLoggedIn = false) {
        $eventsArray = [];

        // 1. Convert the synced bookings structure into your standard array format
        foreach ($page->bookings()->toStructure() as $booking) {
            $title = $booking->title()->value();

            // Optional: swap private title if logged into the Panel
            if ($isLoggedIn && str_starts_with($title, 'Private Reservation')) {
                $contactName = $booking->contact_name()->value();
                $title = "Private Reservation ({$contactName})";
            }

            $eventsArray[] = [
                'id'               => $booking->id()->value(),
                'title'            => $title,
                'setup_time'       => (int)$booking->setup_time()->or(0)->value(),
                'start_date'       => $booking->start_date()->value(),
                'end_date'         => $booking->end_date()->value(),
                'teardown_time'    => (int)$booking->teardown_time()->or(0)->value(),
                'moderation_state' => $booking->moderation_state()->value(),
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
        ];

        return $eventsArray;
    }
    /* OLD FUNCTION
    function rebuildArray($json, $page) {
        
        // Pull in the parent page closing times
        // $parentPage = $page->parent();
        $regularHours = (array)$page->parent()->hours()->yaml();
        $orHours = (array)$page->orhours()->yaml();
        $closeMessage = (string)$page->parent()->closemessage();
        
        // Prep today and tommorow variables
        $today = new DateTime();
        $tomorrow = (clone $today)->modify('+1 day');
        $todayName = $today->format('l');
        $tomorrowName = $tomorrow->format('l');
        
        // Fallback random close times 
        // if close time can't be set for some reason
        $closeTime = $today->format('Y-m-d') . ' 23:00';
        $openTime  = $today->format('Y-m-d') . ' 08:00';

        // Regular hours
        if (! empty($regularHours)) {
            // Look for today’s row
            $idx = array_search($todayName, array_column($regularHours, 'day'));
            if ($idx !== false) {
                $todayRow = $regularHours[$idx];
                // wrap to Sunday if Saturday
                $nextRow  = $regularHours[($idx + 1) % count($regularHours)];
                
                $closeTime = $today->format('Y-m-d') . ' ' . $todayRow['close'];
                $openTime  = $tomorrow->format('Y-m-d') . ' ' . $nextRow['open'];
            }
        }

        // Override Regular hours
        foreach ($orHours as $row) {
            // skip if no date or unparseable
            if (empty($row['ordate'])) {
                continue;
            }
            $specialDate = DateTime::createFromFormat('Y-m-d', $row['ordate']);
            if (! $specialDate) {
                continue;
            }
            // if it really is _today_, take it and stop
            if ($specialDate->format('Y-m-d') === $today->format('Y-m-d')) {
                $closeTime    = $row['orclose'];
                $openTime     = $row['oropen'];
                $closeMessage = trim((string)$row['ormessage']) ?: $closeMessage;
                break;
            }
        }

        // Structure the closing event into an array
        $closeArray = [
            'title' => trim((string)$closeMessage) ?: 'Closed',
            'setup_time' => 0,
            'start_date' => $closeTime,
            'end_date' => $openTime,
            'teardown_time' => 0,
            'moderation_state' => 'approved'
        ];
        // Append the closing event to the end of the array
        $jsonArray[] = $closeArray;
        
        $eventsArray = $jsonArray;
        return $eventsArray;
    }
    */

    // Function to find the next gap in upcoming events greater than 90 minutes
    function findGap(
        array $events,
        int $minGap = 90*60,
        DateTimeImmutable $now = null
    ) {
        $now = $now ?: new DateTimeImmutable;

        // Add setup/teardown to event length
        $padEvents = array_map(function($e){
            $s = (new DateTimeImmutable($e['start_date']))
                    ->sub(new DateInterval('PT'.$e['setup_time'].'M'));
            $t = (new DateTimeImmutable($e['end_date']))
                    ->add(new DateInterval('PT'.$e['teardown_time'].'M'));
            return ['event'=>$e,'padStart'=>$s,'padEnd'=>$t];
        }, $events);

        usort($padEvents, fn($a,$b) => $a['padStart'] <=> $b['padStart']);

        // Set ongoing event if true
        $isEventOngoing = false;
        foreach ($padEvents as $e) {
            if (!$isEventOngoing && $e['padStart'] <= $now && $now <= $e['padEnd']) {
                $isEventOngoing = true;
                break;
            }
        }

        $gaps = [];

        for ($i = 0, $n = count($padEvents) - 1; $i < $n; $i++) {
            $end = $padEvents[$i]['padEnd'];
            $start = $padEvents[$i+1]['padStart'];

            // Only record positive gaps
            if ($end < $start) {
                $gaps[] = [
                    'start_date' => $end->format('g:ia'),
                    'end_date'   => $start->format('g:ia'),
                ];
            }
        }
        // Set default flags for isLastEvent, nextGap, & nextEvent
        $noGap = false;
        $nextGap = null;
        $nextEvent = null;
        // if there are no event gaps, return noGap true
        if (count($gaps) == 0) {
            $noGap = true;
        } else {
            $nextGap = $gaps[0]['start_date'];
        }
        if ($isEventOngoing == false && count($padEvents) > 1) {
            $nextEvent = $padEvents[0]['padStart'];
        }
        foreach ($gaps as $key => &$entry) {
            $start = new DateTime($entry['start_date']);
            $end = new DateTime($entry['end_date']);
            $interval = $end->getTimestamp() - $start->getTimestamp();

            if ($interval < $minGap) {
                unset($gaps[$key]);
            }
        }
        unset($entry); // Break the reference just to be safe

        return [
        //  'gaps'              => $gaps,
            'isEventOngoing'    => $isEventOngoing,
            'noGap'             => $noGap,
            'nextGap'           => $nextGap,
            'nextEvent'         => $nextEvent
        ];

    }
    
    $arrayReady = rebuildArray($jsonFull, $page);

    // if the only event in here is the close‐event
    if (count($arrayReady) === 1) {
        $only   = $arrayReady[0];
        $closeT = new DateTimeImmutable($only['start_date']);
        // bool to determine if room is occupied or available,
        // true is available, false is occupied.
        $roomStatus = true; 
        $timeText = "we will be closing at " . $closeT->format('g:ia');
    }
    else {
        $gapCalc = findGap($arrayReady);
        if ($gapCalc['isEventOngoing'] !== null) {
            // Currently occupied?
            if ($gapCalc['isEventOngoing']) {
                if ($gapCalc['noGap']) {
                    $roomStatus = false;
                    $timeText = "The room will be unavailable for the rest of the day";
                } else {
                    $roomStatus = false;
                    $timeText = "The room will be available again at "
                                . $gapCalc['nextGap'];
                }

            // Currently free
            } else {
                $roomStatus = true;
                $timeText = "The room will be occupied again at "
                                . $gapCalc['nextEvent']->format('g:ia');
                }

        } else {
            // no gap at all
            $roomStatus = false;
            $timeText = "No upcoming events or availability information could be determined.";
        }
    }  

    return [
        'arrayReady' => $arrayReady,
        'roomStatus' => $roomStatus,
        'timeText' => $timeText
    ];
};

?>