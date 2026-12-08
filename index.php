<?php

Kirby::plugin('salinapl/aag-rooms', [
    'options' => [
        'aag-timezone' => 'Etc/UTC',
        'aag-events-rooms' => 'rooms',
        'aag-authUrl' => NULL,
        'aag-feedUrl' => NULL,
        'aag-feedFlags' => NULL,

    ],
    'blueprints' => [
        'pages/rooms' => __DIR__ . '/blueprints/rooms.yml',
        'pages/room' => __DIR__ . '/blueprints/room.yml',
        'pages/aag-reserve' => __DIR__ . '/blueprints/aag-reserve.yml'
    ],
    'controllers' => [
        'room' => require __DIR__ . '/controllers/room.php'
    ],
    'templates' => [
        'rooms' => __DIR__ . '/templates/rooms.php',
        'room' => __DIR__ . '/templates/room.php',
        'room.json' => __DIR__ . '/templates/room.json.php',
        'aag-reserve' => __DIR__ . '/templates/aag-reserve.php'
    ],
    'snippets' => [
        'header-rooms' => __DIR__ . '/snippets/header-rooms.php',
        'schedule' => __DIR__ . '/snippets/schedule.php',
        'timeline' => __DIR__ . '/snippets/timeline.php'
    ],
    // plugin magic happens here
    'routes' => [
        [
            'pattern' => 'sync-rooms',
            'action' => function () {
                // Authenticate as a user with permission to create pages
                $kirby = kirby();
                $kirby->impersonate('kirby');

                // Set the timezone 
                $timezone = $kirby->option('salinapl.aag-rooms.aag-timezone');
                date_default_timezone_set($timezone);

                // Pull current time
                $now = time();

                // Pull Auth URL
                $authUrl = $kirby->option('salinapl.aag-rooms.aag-authUrl');

                // Set page name that the room pages are under
                $parentSlug = $kirby->option('salinapl.aag-rooms.aag-events-rooms');
                $parentPage = page($parentSlug);

                if (!$parentPage) {
                    return new Response('Parent page not found', 'text/plain', 404);
                }
                
                // Grab list of valid room pages
                $roomPages = $parentPage->children()->listed();

                // Gather list of room numbers to pull events for and assemble
                // them into a url string for LibraryCalendar
                $roomNumbers = array_unique(array_filter(array_map('trim', $roomPages->pluck('rmnum', ','))));
                $validRoomNumbers = array_map('strval', $roomNumbers);
                $bookingsByRoom = array_fill_keys($validRoomNumbers, []);
                $roomsAssoc = array_combine($roomNumbers, $roomNumbers);
                $queryString = http_build_query(['rooms' => $roomsAssoc]);

                
                // Build the URL to pull reservations
                $feedUrl = $kirby->option('salinapl.aag-rooms.aag-feedUrl');
                $feedFlags = $kirby->option('salinapl.aag-rooms.aag-feedFlags');

                $jsonUrl = $feedUrl . '?' . $queryString . '&' . $feedFlags;

                // Pull in the oauth info from the env file
                $lc_id = env('LC_API_ID');
                $lc_secret = env('LC_API_SECRET');
                $lc_user =  env('LC_API_USER');
                $lc_pass =  env('LC_API_PASS');

                // Authorization code courtesy of 'https://auth0.com/docs/get-started/authentication-and-authorization-flow/client-credentials-flow/call-your-api-using-the-client-credentials-flow'
                $curl = curl_init();

                curl_setopt_array($curl, [
                CURLOPT_URL => "$authUrl",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "POST",
                CURLOPT_POSTFIELDS => "grant_type=client_credentials&client_id=$lc_id&client_secret=$lc_secret&username=$lc_user&password=$lc_pass",
                CURLOPT_HTTPHEADER => [
                    "content-type: application/x-www-form-urlencoded"
                ],
                ]);

                $lc_token_array = curl_exec($curl);
                $err = curl_error($curl);

                curl_close($curl);

                if ($err) {
                echo "cURL Error #:" . $err;
                } else {

                }

                //decode json token array and extract access token
                $lc_array_decode = json_decode($lc_token_array);
                $lc_token = $lc_array_decode->access_token;

                $curl = curl_init();

                curl_setopt_array($curl, [
                CURLOPT_URL => "$jsonUrl",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
                CURLOPT_HTTPHEADER => [
                    "authorization: Bearer $lc_token",
                    "content-type: application/json"
                ],
                ]);

                $rawJson = curl_exec($curl);

                $err = curl_error($curl);

                curl_close($curl);

                if ($err) {
                echo "cURL Error #:" . $err;
                } else {

                }
                // End Auth0 contributed code

                // Decode the raw JSON string into an associative PHP array
                $json = json_decode($rawJson, true);

                if (!is_array($json)) {
                    return new Response(
                        "Failed to decode JSON.\nURL: {$jsonUrl}\nResponse:\n" . substr((string)$rawJson, 0, 500),
                        'text/plain',
                        502
                    );
                }

                // List of keys to keep in the array then 
                // flip array so keys not in array are removed
                $keptKeys = array_flip ([
                    'title', 
                    'id', 
                    'contact_name',
                    'public', 
                    'setup_time', 
                    'start_date', 
                    'end_date', 
                    'teardown_time', 
                    'moderation_state'
                ]);

                // filter keys and split multi-room events
                foreach ($json as $event) {
                    if (empty($event['room']) || !is_array($event['room'])) {
                        continue;
                    }

                    // Only allow approved room reservations and published library events
                    $allowedStates = ['approved', 'published', 'pending'];
                    if (!in_array($event['moderation_state'] ?? '', $allowedStates, true)) {
                        continue;
                    }

                    // Skip expired events (factoring in teardown_time if present)
                    $teardownSeconds = ((int)($event['teardown_time'] ?? 0)) * 60;
                    $endTimestamp = strtotime($event['end_date'] ?? '') + $teardownSeconds;
                    if ($endTimestamp && $endTimestamp < $now) {
                        continue;
                    }

                    if (isset($event['public']) && filter_var($event['public'], FILTER_VALIDATE_BOOLEAN) === false) {
                        $eventId = $event['id'] ?? 'N/A';
                        $event['title'] = "Private Reservation ({$eventId})";
                    }

                    $baseEvent = array_intersect_key($event, $keptKeys);

                    foreach (array_keys($event['room']) as $roomId) {
                        $roomId = (string)$roomId;

                        // Drop if this room isn't set up in Kirby
                        if (!isset($bookingsByRoom[$roomId])) {
                            continue;
                        }

                        $entry = $baseEvent;
                        $entry['room'] = $roomId;
                        $bookingsByRoom[$roomId][] = $entry;
                    }
                }
                
                // Abort before touching room files if the feed didn't return a valid array
                if (!is_array($json)) {
                    return new Response('Invalid JSON payload', 'text/plain', 502);
                }

                $errors = [];

                foreach ($roomPages as $room) {
                    $rmNum = (string)$room->rmnum()->value();
                    $roomBookings = $bookingsByRoom[$rmNum] ?? [];

                    usort($roomBookings, fn($a, $b) => strtotime($a['start_date']) <=> strtotime($b['start_date']));

                    try {
                        $room->update([
                            'bookings' => Data::encode($roomBookings, 'yaml')
                        ]);
                    } catch (Exception $e) {
                        // Record the error and keep updating the remaining rooms
                        $errors[] = "Room {$rmNum}: " . $e->getMessage();
                    }
                }

                if (!empty($errors)) {
                    return new Response("Sync completed with errors:\n" . implode("\n", $errors), 'text/plain', 500);
                }

                return new Response('Sync complete!', 'text/plain', 200);
                // Debug sync
                /*
                return new Response(
                    json_encode([
                        'status'            => 'Sync complete!',
                        'assembled_url'     => $jsonUrl,
                        'valid_room_nums'   => $roomNumbers,
                        'raw_events_count'  => count($json),
                        'first_raw_event'   => $json[0] ?? null,
                        'bookings_by_room'  => $bookingsByRoom,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                    'application/json',
                    200
                );
                */
            }
        ]
    ]
]);