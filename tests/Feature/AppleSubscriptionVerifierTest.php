<?php

namespace Tests\Feature;

use App\Models\New\Plan;
use App\Services\AppleSubscriptionVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AppleSubscriptionVerifierTest extends TestCase
{
    private function configure(): void
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        openssl_pkey_export($key,$pem);
        config(['services.apple_server'=>['issuer_id'=>'issuer','key_id'=>'key','private_key'=>$pem,
            'bundle_id'=>'test.bundle','environment'=>'Production','products'=>[22=>'month']]]);
        Http::preventStrayRequests();
    }

    private function payload(array $changes=[]): array
    {
        return $changes+['transactionId'=>'receipt','bundleId'=>'test.bundle','environment'=>'Production',
            'productId'=>'month','type'=>'Auto-Renewable Subscription','expiresDate'=>1893456000000,'appAccountToken'=>'alice'];
    }

    private function fake(array $payload): void
    {
        Http::fake(['https://api.storekit.apple.com/inApps/v1/transactions/receipt'=>Http::response([
            'signedTransactionInfo'=>'header.'.JWT::urlsafeB64Encode(json_encode($payload)).'.signature',
        ])]);
    }

    public function test_authenticity_is_obtained_from_apple_server_with_transaction_id_only_client_contract(): void
    {
        $this->configure(); $this->fake($this->payload());
        $plan=new Plan();$plan->id=22;
        $result=app(AppleSubscriptionVerifier::class)->verify('receipt',$plan,'month','alice');
        $this->assertSame('receipt',$result['transactionId']);
        Http::assertSent(fn($request)=>str_starts_with($request->header('Authorization')[0]??'','Bearer '));
    }

    public function test_revoked_or_mismatched_receipt_cannot_activate(): void
    {
        $this->configure();$plan=new Plan();$plan->id=22;
        foreach ([['revocationDate'=>123],['expiresDate'=>1],['productId'=>'year'],['bundleId'=>'wrong'],['appAccountToken'=>'bob'],['environment'=>'Sandbox']] as $changes) {
            $this->fake($this->payload($changes));
            try { app(AppleSubscriptionVerifier::class)->verify('receipt',$plan,'month','alice'); $this->fail('Invalid receipt accepted'); }
            catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        }
    }

    public function test_missing_provider_configuration_fails_without_a_network_request(): void
    {
        config(['services.apple_server'=>[]]);Http::preventStrayRequests();
        $plan=new Plan();$plan->id=22;
        $this->expectException(HttpException::class);
        app(AppleSubscriptionVerifier::class)->verify('receipt',$plan,null,'alice');
    }
}
