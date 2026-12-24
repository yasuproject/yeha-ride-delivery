<?php
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable($root); $dotenv->safeLoad();
$host = $_ENV['DB_HOST'] ?? '127.0.0.1'; $port = (int)($_ENV['DB_PORT'] ?? 3306);
$user = $_ENV['DB_USERNAME'] ?? 'root'; $pass = $_ENV['DB_PASSWORD'] ?? '';
$dbName = $_ENV['DISPATCH_RACE_DB'] ?? 'yeha_ride_dispatch_race_test';
if ($dbName === ($_ENV['DB_DATABASE'] ?? '')) { fwrite(STDERR, "Refusing to use app DB\n"); exit(2); }
$pdo = new PDO("mysql:host={$host};port={$port}", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`"); $pdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
echo "Created DB {$dbName}\n";
$env = $_ENV; $env['APP_ENV']='testing'; $env['DB_CONNECTION']='mysql'; $env['DB_DATABASE']=$dbName; $env['CACHE_STORE']='array'; $env['QUEUE_CONNECTION']='sync'; $env['SESSION_DRIVER']='array'; $env['ABLY_KEY']='';
$proc = proc_open('php artisan migrate:fresh --force', [1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, array_merge(getenv(), $env));
$out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); foreach($pipes as $p) fclose($p); $code=proc_close($proc); echo $out,$err; if($code!==0) exit($code);
putenv('DB_CONNECTION=mysql'); putenv("DB_DATABASE={$dbName}"); $_ENV['DB_CONNECTION']='mysql'; $_ENV['DB_DATABASE']=$dbName; $_SERVER['DB_CONNECTION']='mysql'; $_SERVER['DB_DATABASE']=$dbName;
$app=require $root.'/bootstrap/app.php'; $kernel=$app->make(Illuminate\Contracts\Console\Kernel::class); $kernel->bootstrap();
config(['database.connections.mysql.database'=>$dbName,'cache.default'=>'array','queue.default'=>'sync','services.ably.key'=>'']);
Illuminate\Support\Facades\DB::purge('mysql'); Illuminate\Support\Facades\DB::reconnect('mysql');
$company=App\Models\Company::create(['id'=>'comp_race','name'=>'Race','slug'=>'race','status'=>'active','branding'=>[],'modules'=>[],'fare_config'=>[],'stats'=>[]]);
$ride=App\Models\Ride::create(['id'=>'ride_race_1','reference'=>'YH-RACE-1','company_id'=>$company->id,'passenger_name'=>'Race Passenger','passenger_phone'=>'+251911000000','pickup'=>['name'=>'A','lat'=>13.4967,'lng'=>39.4753],'destination'=>['name'=>'B','lat'=>13.5050,'lng'=>39.4850],'distance_km'=>1.5,'duration_min'=>6,'fare_amount'=>100,'currency'=>'ETB','payment_method'=>'cash','status'=>'searching','source'=>'call_center','drive_type'=>'ride','timeline'=>[],'fare_category'=>'ride_standard','fare_breakdown'=>[]]);
$tokens=[]; for($i=1;$i<=20;$i++){ $token="race-token-{$i}"; $tokens[]=$token; App\Models\Driver::create(['id'=>"drv_race_{$i}",'company_id'=>$company->id,'name'=>"Driver {$i}",'first_name'=>'Driver','last_name'=>(string)$i,'phone'=>'+251922'.str_pad((string)$i,6,'0',STR_PAD_LEFT),'vehicle_model'=>'Toyota','vehicle_color'=>'White','vehicle_type'=>'sedan','plate_number'=>'AA-'.$i,'availability'=>'online','online_intent'=>true,'verification_status'=>'approved','api_token_hash'=>hash('sha256',$token),'wallet_balance'=>500,'last_heartbeat_at'=>now(),'last_location_at'=>now(),'last_seen_at'=>now()]); App\Models\RideDispatchOffer::create(['id'=>"rdo_race_{$i}",'ride_id'=>$ride->id,'driver_id'=>"drv_race_{$i}",'company_id'=>$company->id,'status'=>'pending','sent_at'=>now(),'expires_at'=>now()->addMinutes(5)]); }
echo "Seeded ride + 20 drivers/offers\n";
$worker=$root.'/scripts/dispatch_accept_worker.php';
$procs=[]; $tmp=sys_get_temp_dir();
foreach($tokens as $i=>$token){ $outFile=$tmp.DIRECTORY_SEPARATOR."yeha_race_{$i}.out"; $errFile=$tmp.DIRECTORY_SEPARATOR."yeha_race_{$i}.err"; @unlink($outFile); @unlink($errFile); $cmd="php ".escapeshellarg($worker)." ".escapeshellarg($dbName)." ".escapeshellarg($token)." ".escapeshellarg($ride->id); $p=proc_open($cmd,[1=>['file',$outFile,'w'],2=>['file',$errFile,'w']],$pipes,$root,array_merge(getenv(),$env)); if(!is_resource($p)) throw new RuntimeException('Failed to start worker'); $procs[]=['p'=>$p,'out'=>$outFile,'err'=>$errFile,'token'=>$token]; }
$results=[]; foreach($procs as $p){ $exit=proc_close($p['p']); $stdout=trim((string)@file_get_contents($p['out'])); $stderr=trim((string)@file_get_contents($p['err'])); $results[]=['exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'token'=>$p['token']]; }
$okCount=0;$conflict=0;$other=0;
foreach($results as $r){ $stdout=$r['stdout']; $pos=strpos($stdout,'{'); $json=json_decode($pos!==false?substr($stdout,$pos):$stdout,true); $status=$json['status']??0; $body=$json['body']??[]; if($status===200)$okCount++; elseif($status===409)$conflict++; else $other++; echo sprintf("%s status=%s code=%s\n",$r['token'],$status,$body['code']??($body['message']??'')); if($status===0 && $r['stderr']!=='') echo "  stderr: ".substr($r['stderr'],0,200)."\n"; }
$rideFresh=App\Models\Ride::find($ride->id); $accepted=App\Models\RideDispatchOffer::where('ride_id',$ride->id)->where('status','accepted')->count(); $cancelled=App\Models\RideDispatchOffer::where('ride_id',$ride->id)->where('status','cancelled')->count();
echo "RESULT ok={$okCount} conflict={$conflict} other={$other} accepted_offers={$accepted} cancelled_offers={$cancelled} ride_driver={$rideFresh->driver_id} ride_status={$rideFresh->status}\n";
if($okCount===1 && $conflict===19 && $accepted===1 && $rideFresh->driver_id!==null){ echo "PASS\n"; exit(0); }
echo "FAIL\n"; exit(1);

