<?php

// Set clean JSON headers (Kirby sets application/json automatically, 
// but adding CORS/cache headers helps external displays like TRMNL)
header('Access-Control-Allow-Origin: *');

$payload = [
    'room'       => $page->title()->value(),
    'updated_at' => date('c'),
    'isOccupied' => $isOccupied,
    'statusText' => $statusText,
    'events'     => $eventsArray,
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>