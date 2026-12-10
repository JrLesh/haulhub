<?php
// Local development only. Run using PHP CLI from the HaulHub checkout.
declare(strict_types=1);

const HH_CONTAINER = 'haulhub-local-postgres-1';
const HH_DB = 'haulhub_dev';
const HH_USER = 'haulhub_dev';

function requireTrue(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function docker(array $args, string $label): string {
    $err = tempnam(sys_get_temp_dir(), 'hhf4');
    requireTrue($err !== false, 'Cannot allocate temporary command output.');
    try {
        $p = proc_open(array_merge(['docker'], $args), [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$err,'w']], $pipes, null, null, ['bypass_shell'=>true]);
        requireTrue(is_resource($p), "$label: unable to start Docker.");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $code = proc_close($p);
        requireTrue($code === 0 && is_string($out), "$label failed (exit $code). No success inferred.");
        return trim($out);
    } finally { @unlink($err); }
}
function sql(string $db, string $query): string {
    requireTrue($db === HH_DB || preg_match('/^haulhub_recovery_[0-9]{14}_[a-f0-9]{8}$/D', $db) === 1, 'Database target refused.');
    return docker(['exec',HH_CONTAINER,'psql','-X','-qAt','-w','-U',HH_USER,'-d',$db,'-v','ON_ERROR_STOP=1','-c',$query], 'Database inspection');
}
function snapshot(string $db): array {
    requireTrue(sql($db, 'SELECT current_database()') === $db, 'Unexpected database.');
    $docs = json_decode(sql($db, <<<'SQL'
SELECT COALESCE(json_agg(row_to_json(x) ORDER BY x.id, x.shipment_id), '[]'::json)::text FROM (
 SELECT d.id::text, d.owner_org_id::text, d.storage_key, d.size_bytes, d.sha256::text, d.mime_type, d.scan_state, p.shipment_id::text
 FROM haulhub.documents d LEFT JOIN haulhub.pod_versions p ON p.document_id=d.id
) x
SQL), true, 512, JSON_THROW_ON_ERROR);
    $counts = json_decode(sql($db, <<<'SQL'
SELECT json_build_object('users',(SELECT count(*) FROM haulhub.users),'organisations',(SELECT count(*) FROM haulhub.organisations),'memberships',(SELECT count(*) FROM haulhub.memberships),'loads',(SELECT count(*) FROM haulhub.loads),'bookings',(SELECT count(*) FROM haulhub.bookings),'shipments',(SELECT count(*) FROM haulhub.shipments),'shipment_events',(SELECT count(*) FROM haulhub.shipment_events),'documents',(SELECT count(*) FROM haulhub.documents),'pod_versions',(SELECT count(*) FROM haulhub.pod_versions),'invoices',(SELECT count(*) FROM haulhub.invoices),'settlement_entries',(SELECT count(*) FROM haulhub.settlement_entries),'audit_events',(SELECT count(*) FROM haulhub.audit_events))::text
SQL), true, 512, JSON_THROW_ON_ERROR);
    requireTrue(is_array($docs) && is_array($counts) && count($docs) === (int)$counts['documents'], 'Duplicate or incomplete document inventory.');
    return ['counts'=>$counts,'documents'=>$docs];
}
function relativeDocument(array $d): string {
    $uuid = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D';
    foreach (['id','owner_org_id'] as $k) requireTrue(is_string($d[$k] ?? null) && preg_match($uuid,$d[$k]) === 1, 'Invalid document identity.');
    $pod = $d['shipment_id'] ?? null;
    requireTrue($pod === null || (is_string($pod) && preg_match($uuid,$pod) === 1), 'Invalid POD identity.');
    $key = $pod === null ? $d['owner_org_id'].'/'.$d['id'] : 'pod/'.$pod.'/'.$d['id'];
    requireTrue(($d['storage_key'] ?? null) === $key, 'Noncanonical document storage key.');
    requireTrue(is_string($d['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$d['sha256']) === 1 && is_int($d['size_bytes'] ?? null) && $d['size_bytes'] >= 1 && $d['size_bytes'] <= 10485760, 'Invalid document integrity metadata.');
    return ($pod === null ? 'haulhub-compliance/' : 'haulhub-pod/').$key;
}
function inside(string $path, string $root): bool {
    $p = str_replace('\\','/',$path); $r = rtrim(str_replace('\\','/',$root),'/');
    if (PHP_OS_FAMILY === 'Windows') { $p = strtolower($p); $r = strtolower($r); }
    return $p === $r || str_starts_with($p,$r.'/');
}
function ensureDirectory(string $path): void {
    requireTrue(is_dir($path) || @mkdir($path,0700,true), 'Cannot create backup/recovery directory.');
}
function verifiedFile(string $root, string $relative, array $d): string {
    $base = realpath($root); $path = $root.'/'.$relative; $actual = realpath($path);
    requireTrue($base !== false && $actual !== false && inside($actual,$base) && is_file($actual) && !is_link($path), 'Missing or unsafe file: '.$relative);
    clearstatcache(true,$actual);
    requireTrue(filesize($actual) === $d['size_bytes'] && hash_file('sha256',$actual) === $d['sha256'], 'Document checksum/size mismatch: '.$relative);
    return $actual;
}
function copyEvidence(string $from, string $to, array $docs): void {
    foreach ($docs as $d) {
        $relative = relativeDocument($d); $source = verifiedFile($from,$relative,$d);
        $dest = $to.'/'.$relative; ensureDirectory(dirname($dest));
        requireTrue(!file_exists($dest) && @copy($source,$dest), 'Cannot copy document: '.$relative);
        verifiedFile($to,$relative,$d);
    }
}
function digest(string $path): string {
    $hash = is_file($path) ? hash_file('sha256',$path) : false;
    requireTrue(is_string($hash), 'Backup artifact is missing or unreadable.');
    return $hash;
}
function noWriters(): void {
    requireTrue(sql(HH_DB,"SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid()") === '0', 'Other database sessions exist. Stop backend, workers, scheduler and other database clients first.');
}
function runDrill(string $parent): void {
    $host = getenv('DOCKER_HOST');
    requireTrue($host === false || $host === '' || str_starts_with($host,'npipe://') || str_starts_with($host,'unix://'), 'Remote Docker host refused.');
    $endpoint = docker(['context','inspect','--format','{{.Endpoints.docker.Host}}'], 'Docker context verification');
    requireTrue(str_starts_with($endpoint,'npipe://') || str_starts_with($endpoint,'unix://'), 'Remote Docker context refused.');
    $repo = realpath(__DIR__.'/..'); requireTrue($repo !== false, 'Checkout not found.');
    requireTrue(is_dir($parent), 'Create a protected backup parent directory outside the checkout first.');
    $parent = realpath($parent); requireTrue($parent !== false && !inside($parent,$repo), 'Backup destination must be outside the checkout.');
    $source = $repo.'/backend/storage/app/private';
    $id = gmdate('YmdHis').'_'.bin2hex(random_bytes(4));
    $db = 'haulhub_recovery_'.$id; $folder = $parent.'/haulhub_'.$id;
    $remoteDir = '/tmp/haulhub_f4_'.$id; $remote = $remoteDir.'/database.dump';
    $dump = $folder.'/database.dump'; $manifest = $folder.'/manifest.json';
    requireTrue(!file_exists($folder) && @mkdir($folder,0700), 'Backup directory already exists or cannot be created.');
    echo "Backup folder: $folder\nRecovery database: $db\n";
    noWriters(); $before = snapshot(HH_DB);
    echo 'Source inventory verified: '.count($before['documents'])." referenced documents.\n";
    docker(['exec',HH_CONTAINER,'mkdir','-m','700',$remoteDir], 'Private temporary directory');
    try {
        docker(['exec',HH_CONTAINER,'pg_dump','-w','-U',HH_USER,'-d',HH_DB,'-Fc','-f',$remote], 'Database backup');
        docker(['cp',HH_CONTAINER.':'.$remote,$dump], 'Copy database archive');
        requireTrue(is_file($dump) && filesize($dump)>0, 'Database backup is empty.');
        $dumpHash = digest($dump);
        ensureDirectory($folder.'/documents');
        copyEvidence($source,$folder.'/documents',$before['documents']);
        noWriters(); requireTrue(snapshot(HH_DB) === $before, 'Source inventory/counts changed during backup.');
        foreach ($before['documents'] as $d) verifiedFile($source,relativeDocument($d),$d);
        $data = ['format'=>1,'source_database'=>HH_DB,'created_utc'=>gmdate('c'),'database_sha256'=>$dumpHash,'snapshot'=>$before];
        requireTrue(file_put_contents($manifest,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n",LOCK_EX)!==false,'Manifest write failed.');
        $manifestHash = digest($manifest);
        requireTrue(file_put_contents($folder.'/manifest.sha256',$manifestHash."\n",LOCK_EX)!==false,'Manifest checksum write failed.');
        echo 'Backup copied and verified: '.count($before['documents'])." referenced documents.\n";
        // Restore the host backup, not the original temporary dump. No --clean or --create.
        requireTrue(digest($dump)===$dumpHash && digest($manifest)===$manifestHash,'Backup integrity verification failed.');
        docker(['exec',HH_CONTAINER,'rm','-f',$remote], 'Remove temporary source dump');
        docker(['cp',$dump,HH_CONTAINER.':'.$remote], 'Copy backup for recovery');
        $remoteHash = docker(['exec',HH_CONTAINER,'sha256sum',$remote], 'Verify recovery archive');
        requireTrue(str_starts_with($remoteHash,$dumpHash.' '), 'Recovery archive checksum mismatch.');
        docker(['exec',HH_CONTAINER,'pg_restore','--list',$remote], 'Read archive catalogue');
        docker(['exec',HH_CONTAINER,'createdb','-w','-U',HH_USER,'-T','template0',$db], 'Create new isolated recovery database');
        docker(['exec',HH_CONTAINER,'pg_restore','-w','-U',HH_USER,'-d',$db,'--exit-on-error','--single-transaction',$remote], 'Restore database');
        $restored = snapshot($db); requireTrue($restored === $before, 'Restored inventory/counts differ.');
        ensureDirectory($folder.'/recovered-documents');
        copyEvidence($folder.'/documents',$folder.'/recovered-documents',$restored['documents']);
        requireTrue(digest($dump)===$dumpHash && digest($manifest)===$manifestHash,'Backup changed during recovery.');
        $result = ['recovery_database'=>$db,'database_counts'=>$restored['counts'],'verified_documents'=>count($restored['documents']),'verified_utc'=>gmdate('c')];
        requireTrue(file_put_contents($folder.'/recovery-result.json',json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n",LOCK_EX)!==false,'Recovery result write failed.');
        echo "Recovery drill passed: database counts and document hashes match.\n";
        echo 'Verified documents: '.count($restored['documents'])."\n";
        echo "Recovery database retained: $db\n";
    } finally {
        try { docker(['exec',HH_CONTAINER,'rm','-f',$remote], 'Temporary dump cleanup'); docker(['exec',HH_CONTAINER,'rmdir',$remoteDir], 'Temporary directory cleanup'); }
        catch (Throwable) { fwrite(STDERR,"Warning: temporary container backup cleanup failed. Inspect $remoteDir.\n"); }
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        requireTrue(PHP_SAPI==='cli' && count($argv)===3 && $argv[1]==='--local-drill','Usage: php scripts/haulhub-recovery-drill.php --local-drill <existing protected backup directory>');
        runDrill($argv[2]);
    } catch (Throwable $e) { fwrite(STDERR,'Recovery drill not verified: '.$e->getMessage()."\n"); exit(1); }
}
