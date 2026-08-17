<?php

declare(strict_types=1);

namespace App\Cloudflare\Api;

interface CloudflareApiClientInterface
{
    /** @return array{id:string,status:string,expires_on:?string} */
    public function verifyToken(string $token, ?string $accountIdentifier = null): array;

    /** @return list<array{id:string,name:string,status:string,paused:bool,account_id:?string}> */
    public function listZones(string $token, ?string $accountIdentifier): array;

    /** @return list<array{id:string,type:string,name:string,content:string,ttl:int,proxied:bool,comment:?string}> */
    public function listRecords(string $token, string $zoneIdentifier, string $name): array;

    /** @param array{type:string,name:string,content:string,ttl:int,proxied:bool,comment:string} $record */
    public function createRecord(string $token, string $zoneIdentifier, array $record): array;

    /** @param array{type:string,name:string,content:string,ttl:int,proxied:bool,comment:string} $record */
    public function updateRecord(string $token, string $zoneIdentifier, string $recordIdentifier, array $record): array;

    public function deleteRecord(string $token, string $zoneIdentifier, string $recordIdentifier): void;
}
