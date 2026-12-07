<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\SessionTokenModel;
use App\Models\New\Devices;
use App\Services\Chat\ChatPublicationCapabilityIssuer;
$session = SessionTokenModel::query()->where('access_token', 'race-access')->firstOrFail();
Devices::query()->updateOrCreate(['user_id'=>'alice','device_token'=>'dev-a'], ['status'=>'active','device_name'=>'Race device','device_type'=>'mobile']);
$issuer = app(ChatPublicationCapabilityIssuer::class);
$bundle = $issuer->issueBundle($session, 'alice', 'race-room');
// This adapter is deliberately production-shaped: identities and proofs come
// from the real issuer, and each role is validated by the real restricted
// client factory before the fixture is handed to the Emulator harness.
$factory = app(\App\Services\Chat\ChatRestrictedFirebaseClientFactory::class);
foreach (['publisher', 'coordinator', 'allocator'] as $role) {
    $factory->client($bundle[$role], $role);
}
echo json_encode(['session_id'=>$session->getKey(), 'binding'=>hash('sha256', $session->getKey().':'.$session->device_id), 'capability'=>$bundle['publisher'], 'capability_bundle'=>$bundle], JSON_THROW_ON_ERROR).PHP_EOL;
