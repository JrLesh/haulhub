<?php

namespace App\Support\Documents;

use App\Domain\Organisations\OrganisationService;
use App\Domain\Shipments\ShipmentService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class TrustedDocumentScan
{
    public function __construct(private OrganisationService $orgs, private ShipmentService $shipments) {}

    private function disk(object $doc): FilesystemAdapter
    {
        $pods = DB::table('haulhub.pod_versions as p')->join('haulhub.shipments as s','s.id','=','p.shipment_id')
            ->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('p.document_id',$doc->id)
            ->get(['p.shipment_id','b.carrier_org_id']);
        if ($pods->isEmpty() && DocumentIntegrity::complianceKey($doc)) return $this->orgs->disk();
        if ($pods->count() === 1 && $pods[0]->carrier_org_id === $doc->owner_org_id
            && Str::isUuid($doc->id) && Str::isUuid($pods[0]->shipment_id)
            && $doc->storage_key === 'pod/'.$pods[0]->shipment_id.'/'.$doc->id) return $this->shipments->disk();
        throw new RuntimeException('Document storage purpose mismatch.');
    }

    private function snapshot(object $doc): string
    {
        $disk = $this->disk($doc);
        $size = (int)$doc->size_bytes;
        if ($size < 1 || $size > DocumentIntegrity::MAX_BYTES || !in_array($doc->mime_type, DocumentIntegrity::MIME_TYPES,true)) {
            throw new RuntimeException('Invalid document metadata.');
        }
        $path = $disk->path($doc->storage_key);
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Document missing or invalid.');
        $bytes = @file_get_contents($path, false, null, 0, $size + 1);
        if (!is_string($bytes) || strlen($bytes) !== $size || !hash_equals($doc->sha256, hash('sha256',$bytes))) {
            throw new RuntimeException('Document integrity failure.');
        }
        return $bytes;
    }

    /** Internal service only. The console supplies the actual ClamAV client, never a user verdict. */
    public function scan(string $id, callable $scanner): string
    {
        if (!Str::isUuid($id)) throw new RuntimeException('Invalid document identifier.');
        $doc = DB::table('haulhub.documents')->where('id',$id)->first();
        if (!$doc || $doc->scan_state !== 'quarantined') throw new RuntimeException('Document not quarantined.');
        $bytes = $this->snapshot($doc);
        $result = $scanner($bytes);
        if (!in_array($result,['clean','rejected'],true)) throw new RuntimeException('Invalid scan result.');
        // Do not hold database locks during scanner I/O. Recheck exact bytes under the existing organisation lock.
        return DB::transaction(function () use ($doc,$result) {
            $this->orgs->organisation($doc->owner_org_id,true);
            $current = DB::table('haulhub.documents')->where('id',$doc->id)->lockForUpdate()->first();
            if (!$current || $current->scan_state !== 'quarantined' || $current->owner_org_id !== $doc->owner_org_id
                || $current->storage_key !== $doc->storage_key || $current->sha256 !== $doc->sha256
                || (int)$current->size_bytes !== (int)$doc->size_bytes || $current->mime_type !== $doc->mime_type) {
                throw new RuntimeException('Document changed during scan.');
            }
            $this->snapshot($current);
            DB::table('haulhub.documents')->where('id',$doc->id)->update(['scan_state'=>$result,'scanned_at'=>now()]);
            DB::table('haulhub.audit_events')->insert([
                'org_id'=>$doc->owner_org_id,'resource_type'=>'document','resource_id'=>$doc->id,
                'action'=>'document.scan.'.$result,'reason'=>'Trusted ClamAV stream scan','request_id'=>(string)Str::uuid(),
                'metadata'=>json_encode(['scanner'=>'clamav','sha256'=>$doc->sha256,'size_bytes'=>(int)$doc->size_bytes],JSON_THROW_ON_ERROR),
            ]);
            return $result;
        });
    }
}
