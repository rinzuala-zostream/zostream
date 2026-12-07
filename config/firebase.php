<?php

return [
    'project_id' => env('FIREBASE_PROJECT_ID', env('GOOGLE_CLOUD_PROJECT')),
    'credentials' => env('FIREBASE_CREDENTIALS', storage_path('app/firebase/zostream.json')),
    'database_url' => env('FIREBASE_DATABASE_URL'),
];
