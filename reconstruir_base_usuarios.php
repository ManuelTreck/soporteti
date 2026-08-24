<?php
require 'conexion.php';
require 'auth.php';
if (session_status() === PHP_SESSION_NONE) session_start();

function h($v){ return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function normalizarRut($rut){ return str_replace(['.',' ','\t','\r','\n'], '', trim((string)$rut)); }
function normalizarMac($mac){ $mac=strtoupper(trim((string)$mac)); $mac=preg_replace('/[^A-F0-9]/','',$mac); return strlen($mac)===12 ? implode('-',str_split($mac,2)) : ''; }
function macKey($mac){ return strtoupper(preg_replace('/[^A-F0-9]/','',(string)$mac)); }
function limpiarTexto($v){ $v=trim((string)$v); return strtoupper($v)==='NULL' ? '' : $v; }
function normalizarHeader($h){ $h=mb_strtolower(trim((string)$h),'UTF-8'); $h=str_replace(['á','é','í','ó','ú','ñ','ü'],['a','e','i','o','u','n','u'],$h); return preg_replace('/[^a-z0-9]+/u','',$h); }
function detectarSeparador($linea){ $c=[','=>substr_count($linea,','), ';'=>substr_count($linea,';'), "\t"=>substr_count($linea,"\t")]; arsort($c); $sep=array_key_first($c); return ($c[$sep]??0)>0 ? $sep : ','; }
function fechaSql($fecha){
    $fecha=trim((string)$fecha); if($fecha===''||strtoupper($fecha)==='NULL'||$fecha==='0000-00-00'||$fecha==='-') return null;
    if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$fecha)) return $fecha;
    if(preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/',$fecha,$m)){ $y=(int)$m[3]; if($y<100)$y+=2000; if(checkdate((int)$m[2],(int)$m[1],$y)) return sprintf('%04d-%02d-%02d',$y,(int)$m[2],(int)$m[1]); }
    $ts=strtotime($fecha); return $ts ? date('Y-m-d',$ts) : null;
}
function generarRutSinRut(PDO $pdo){
    for($i=0;$i<80;$i++){ $rut=(string)random_int(90000000,99999999); $st=$pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE rut=?'); $st->execute([$rut]); if((int)$st->fetchColumn()===0) return $rut; }
    return (string)(90000000+(int)date('His'));
}
function correoKey($correo){ return mb_strtolower(trim((string)$correo),'UTF-8'); }
function limpiarNombre($nombre){ $nombre=limpiarTexto($nombre); return trim(preg_replace('/\s*-\s*Treck\s*S\.?A\.?\s*$/iu','',$nombre)); }
function nombreDesdeCorreo($correo){ $local=explode('@',correoKey($correo))[0]??''; $local=preg_replace('/[^a-z0-9\.]+/i',' ',$local); $p=preg_split('/[\.\s]+/',$local,-1,PREG_SPLIT_NO_EMPTY); return $p ? trim(implode(' ',array_map(fn($x)=>ucfirst(mb_strtolower($x,'UTF-8')),$p))) : ''; }
function campo($row,$aliases){ foreach($aliases as $a){ $k=normalizarHeader($a); if(array_key_exists($k,$row)) return limpiarTexto($row[$k]); } return ''; }
function unirNoVacio($actual,$nuevo){ $nuevo=limpiarTexto($nuevo); return $nuevo!=='' ? $nuevo : limpiarTexto($actual); }

$campos_usuario=['rut','dv','nombre','area','cargo','sucursal','sexo','bloqueado','f_desvinculado','fecha_ingreso','correo','pass_correo','celular','anexo','modelo_telefono_fijo','numero_fijo','fecha_entrega_celular','modelo_celular','mac_asig','windows','procesador','memoria','nombre_equipo','tipo_equipo','impresora_asig','monitor','tarjeta_wifi','usuario_remoto','servidor','compartido','clave_remoto','usuario_sap','licencia_sap'];

function leerCsvHistorico($file){
    $out=['ok'=>false,'error'=>'','rows'=>[],'total'=>0,'archivo'=>$file['name']??'archivo.csv','sep'=>','];
    if(!isset($file['tmp_name'])||!is_uploaded_file($file['tmp_name'])){ $out['error']='Archivo no válido.'; return $out; }
    $fh=fopen($file['tmp_name'],'r'); if(!$fh){ $out['error']='No se pudo abrir el CSV.'; return $out; }
    $primera=fgets($fh); if($primera===false){ fclose($fh); $out['error']='CSV vacío.'; return $out; }
    $primera=preg_replace('/^\xEF\xBB\xBF/','',$primera); $sep=detectarSeparador($primera); $out['sep']=$sep; rewind($fh);
    $headers=fgetcsv($fh,0,$sep); if(!$headers){ fclose($fh); $out['error']='No se pudieron leer encabezados.'; return $out; }
    $hn=[]; foreach($headers as $i=>$head){ $hn[$i]=normalizarHeader($head); }
    $tieneCorreo=in_array('correo',$hn,true)||in_array('email',$hn,true)||in_array('mail',$hn,true)||in_array('userprincipalname',$hn,true);
    $tieneRut=in_array('rut',$hn,true);
    if(!$tieneCorreo && !$tieneRut){ fclose($fh); $out['error']='Falta columna Correo o Rut.'; return $out; }
    while(($data=fgetcsv($fh,0,$sep))!==false){
        if(!$data || count(array_filter($data,fn($x)=>trim((string)$x)!==''))===0) continue;
        $raw=[]; foreach($hn as $i=>$head){ if($head!=='') $raw[$head]=$data[$i]??''; }
        $correo=correoKey(campo($raw,['Correo','Email','Mail','User principal name']));
        $nombre=limpiarNombre(campo($raw,['Nombre','Display name','DisplayName'])); if($nombre==='' && $correo!=='') $nombre=nombreDesdeCorreo($correo);
        $out['rows'][]=[
            'rut'=>normalizarRut(campo($raw,['Rut','RUT'])),'dv'=>strtoupper(campo($raw,['Dv','DV'])),'nombre'=>$nombre,
            'area'=>campo($raw,['Area','Área','Departamento','Department']),'cargo'=>campo($raw,['CCosto','Centro Costo','CentroCosto','Cargo','Title']),
            'sucursal'=>campo($raw,['Sucursal','Office','City']),'sexo'=>campo($raw,['Sexo','Genero','Género']),'correo'=>$correo,
            'celular'=>campo($raw,['Celular','Telefono','Teléfono']),'numero_fijo'=>campo($raw,['NumeroFijo','NúmeroFijo','Numero Fijo','Número Fijo']),
            'fecha_ingreso'=>fechaSql(campo($raw,['Fingreso','Fecha Ingreso','fecha_ingreso'])),'estado_csv'=>campo($raw,['Estado']),
            'mac_asig'=>normalizarMac(campo($raw,['MacAsig','Mac Asig','MAC','mac_asig'])),'nombre_equipo'=>campo($raw,['NomEquipo','Nombre Equipo','nombre_equipo']),
            'windows'=>campo($raw,['Windows','Sistema']),'marca'=>campo($raw,['Marca']),'modelo_celular'=>campo($raw,['ModeloCelular','modelo_celular']),
            'impresora_asig'=>campo($raw,['Impresora','impresora_asig','ImpresoraAsig']),'archivo_origen'=>$out['archivo']
        ];
    }
    fclose($fh); $out['total']=count($out['rows']); $out['ok']=true; return $out;
}

$mensaje=''; $error=''; $preview=null;

if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['accion']??'')==='comparar'){
    $archivos=$_FILES['csvs']??null; $todos=[]; $errores=[]; $leidos=0;
    if(!$archivos || empty($archivos['name'][0])) $error='Selecciona uno o más CSV históricos.';
    else{
        for($i=0;$i<count($archivos['name']);$i++){
            if(($archivos['error'][$i]??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){ $errores[]=($archivos['name'][$i]??'archivo').': error al subir.'; continue; }
            $file=['name'=>$archivos['name'][$i],'type'=>$archivos['type'][$i]??'','tmp_name'=>$archivos['tmp_name'][$i],'error'=>$archivos['error'][$i],'size'=>$archivos['size'][$i]??0];
            $res=leerCsvHistorico($file); if(!$res['ok']){ $errores[]=$res['archivo'].': '.$res['error']; continue; }
            $leidos+=$res['total']; foreach($res['rows'] as $r) $todos[]=$r;
        }
        $con=[]; foreach($todos as $r){
            $key=$r['correo']!==''?'correo:'.$r['correo']:($r['rut']!==''?'rut:'.$r['rut']:'nombre:'.mb_strtolower($r['nombre'],'UTF-8').':'.mb_strtolower($r['sucursal'],'UTF-8'));
            if(!isset($con[$key])) $con[$key]=$r; else foreach($r as $k=>$v){ $con[$key][$k]=($k==='archivo_origen')?($con[$key][$k].', '.$v):unirNoVacio($con[$key][$k]??'',$v); }
        }
        $rows=array_values($con);
        $porCorreo=[]; $porRut=[]; $usuariosActuales=$pdo->query('SELECT * FROM usuarios')->fetchAll(PDO::FETCH_ASSOC);
        foreach($usuariosActuales as $u){ $c=correoKey($u['correo']??''); if($c!=='') $porCorreo[$c]=$u; $r=normalizarRut($u['rut']??''); if($r!=='') $porRut[$r]=$u; }
        $acciones=[]; $stats=['leidos'=>$leidos,'consolidados'=>count($rows),'actualizar_correo'=>0,'actualizar_rut'=>0,'crear'=>0,'reactivar'=>0,'con_pc'=>0,'sin_correo'=>0,'conflictos_mac'=>0,'errores'=>$errores];
        foreach($rows as $r){
            if($r['correo']==='')$stats['sin_correo']++; if($r['mac_asig']!==''||$r['nombre_equipo']!=='')$stats['con_pc']++;
            $existente=null; $match='nuevo';
            if($r['correo']!=='' && isset($porCorreo[$r['correo']])){ $existente=$porCorreo[$r['correo']]; $match='correo'; $stats['actualizar_correo']++; }
            elseif($r['rut']!=='' && isset($porRut[$r['rut']])){ $existente=$porRut[$r['rut']]; $match='rut'; $stats['actualizar_rut']++; }
            else $stats['crear']++;
            $estaBloq=$existente && in_array(mb_strtolower(trim((string)($existente['bloqueado']??'')),'UTF-8'),['si','sí','1','bloqueado'],true);
            $estaDesv=$existente && trim((string)($existente['f_desvinculado']??''))!=='' && trim((string)($existente['f_desvinculado']??''))!=='0000-00-00';
            if($existente && ($estaBloq||$estaDesv)) $stats['reactivar']++;
            $conf=null; if($r['mac_asig']!==''){
                $rutEx=$existente['rut']??''; $st=$pdo->prepare("SELECT rut,nombre,correo,sucursal FROM usuarios WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', ''))=? AND (?='' OR rut<>?) LIMIT 1");
                $st->execute([macKey($r['mac_asig']),$rutEx,$rutEx]); $conf=$st->fetch(PDO::FETCH_ASSOC)?:null; if($conf)$stats['conflictos_mac']++;
            }
            $acciones[]=['match'=>$match,'csv'=>$r,'existente'=>$existente,'conflicto_mac'=>$conf];
        }
        $_SESSION['reconstruir_base_acciones']=$acciones; $_SESSION['reconstruir_base_stats']=$stats; $preview=['acciones'=>$acciones,'stats'=>$stats]; $mensaje='CSV históricos cargados. Revisa el resumen antes de aplicar.';
    }
}

if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['accion']??'')==='aplicar'){
    $acciones=$_SESSION['reconstruir_base_acciones']??[]; $reactivar=isset($_POST['reactivar_importados']); $respetar_desv=isset($_POST['respetar_estado_desvinculado']); $actualizar_pc=isset($_POST['actualizar_pc']); $crear_nuevos=isset($_POST['crear_nuevos']); $limpiar_mac_conflicto=isset($_POST['limpiar_mac_conflicto']);
    if(!$acciones) $error='No hay una comparación cargada. Primero sube los CSV.';
    else{
        $creados=0; $actualizados=0; $saltados=0;
        foreach($acciones as $a){
            $r=$a['csv']; $e=$a['existente']; $conf=$a['conflicto_mac'];
            if($conf && !$limpiar_mac_conflicto){ $saltados++; continue; }
            if($conf && $limpiar_mac_conflicto && $r['mac_asig']!==''){
                $st=$pdo->prepare("UPDATE usuarios SET mac_asig='', nombre_equipo='', windows='', procesador='', memoria='', tipo_equipo='' WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', ''))=?");
                $st->execute([macKey($r['mac_asig'])]);
            }
            $bloq='No'; $fdes=null;
            if($respetar_desv && preg_match('/desv|baja|bloq/i',$r['estado_csv'])){ $bloq='Si'; $fdes=date('Y-m-d'); }
            elseif(!$reactivar && $e){ $bloq=$e['bloqueado']??'No'; $fdes=($e['f_desvinculado']??'')?:null; }
            $datos=['rut'=>$r['rut'],'dv'=>$r['dv'],'nombre'=>$r['nombre'],'area'=>$r['area'],'cargo'=>$r['cargo'],'sucursal'=>$r['sucursal'],'sexo'=>$r['sexo'],'bloqueado'=>$bloq,'f_desvinculado'=>$fdes,'fecha_ingreso'=>$r['fecha_ingreso'],'correo'=>$r['correo'],'pass_correo'=>'','celular'=>$r['celular'],'anexo'=>'','modelo_telefono_fijo'=>'','numero_fijo'=>$r['numero_fijo'],'fecha_entrega_celular'=>null,'modelo_celular'=>$r['modelo_celular'],'mac_asig'=>$actualizar_pc?$r['mac_asig']:'','windows'=>$actualizar_pc?$r['windows']:'','procesador'=>'','memoria'=>'','nombre_equipo'=>$actualizar_pc?$r['nombre_equipo']:'','tipo_equipo'=>'','impresora_asig'=>$r['impresora_asig'],'monitor'=>'','tarjeta_wifi'=>'','usuario_remoto'=>'','servidor'=>'','compartido'=>'','clave_remoto'=>'','usuario_sap'=>'','licencia_sap'=>''];
            if($e){
                foreach($datos as $k=>$v){ if(in_array($k,['rut','dv'],true)) continue; if(($v===''||$v===null) && isset($e[$k])) $datos[$k]=$e[$k]; }
                if($reactivar){ $datos['bloqueado']=$bloq; $datos['f_desvinculado']=$fdes; }
                $sets=[];$params=[]; foreach($campos_usuario as $c){ if($c==='rut') continue; $sets[]="$c=?"; $params[]=$datos[$c]??null; } $params[]=$e['rut'];
                $st=$pdo->prepare('UPDATE usuarios SET '.implode(', ',$sets).' WHERE rut=?'); $st->execute($params); $actualizados++;
            } else {
                if(!$crear_nuevos) continue;
                if($datos['rut']===''){ $datos['rut']=generarRutSinRut($pdo); $datos['dv']='0'; }
                if($datos['dv']==='') $datos['dv']='0'; if($datos['nombre']==='') $datos['nombre']=$datos['correo']!==''?nombreDesdeCorreo($datos['correo']):'Sin nombre';
                $cols=implode(', ',$campos_usuario); $marks=implode(', ',array_fill(0,count($campos_usuario),'?')); $st=$pdo->prepare("INSERT INTO usuarios ($cols) VALUES ($marks)"); $st->execute(array_map(fn($c)=>$datos[$c]??null,$campos_usuario)); $creados++;
            }
            if($actualizar_pc && $r['mac_asig']!==''){
                try{ $st=$pdo->prepare("UPDATE equipos SET usuario_asignado=?, sucursal_usuario=?, area_usuario=?, fecha_asignacion=CURDATE(), origen_asignacion='Reconstrucción CSV histórico' WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', ''))=?"); $st->execute([$datos['nombre'],$datos['sucursal'],$datos['area'],macKey($r['mac_asig'])]); }catch(PDOException $ex){}
            }
        }
        unset($_SESSION['reconstruir_base_acciones'],$_SESSION['reconstruir_base_stats']); $mensaje="Restauración aplicada. Actualizados: $actualizados · Creados: $creados · Saltados por conflicto MAC: $saltados.";
    }
}
if(!$preview && isset($_SESSION['reconstruir_base_acciones'])) $preview=['acciones'=>$_SESSION['reconstruir_base_acciones'],'stats'=>$_SESSION['reconstruir_base_stats']??[]];
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Reconstruir base usuarios</title><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="css/estilos.css"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"><style>
:root{--yellow:#ffc107;--black:#111;--cyan:#17a2b8;--red:#dc3545;--green:#28a745;--gray:#f1f3f6}body{margin:0;background:var(--gray);font-family:Arial,Helvetica,sans-serif;color:#111}.main-content{min-height:100vh;padding:28px 34px}.card{background:#fff;border-top:5px solid #111;border-radius:14px;padding:22px;margin:0 auto 18px;max-width:1280px;box-shadow:0 6px 18px rgba(0,0,0,.06)}h1{margin:0 0 10px;font-size:28px;font-weight:900}p{color:#444;line-height:1.35}.form-grid{display:grid;grid-template-columns:1fr auto auto;gap:12px;align-items:end;margin-top:16px}label{display:block;font-size:12px;font-weight:900;text-transform:uppercase;margin-bottom:7px}input[type=file]{width:100%;height:44px;border:1px solid #ddd;border-radius:8px;padding:10px;background:#fff;font-weight:800}.btn{height:46px;border:none;border-radius:9px;font-weight:900;text-transform:uppercase;cursor:pointer;padding:0 18px;display:inline-flex;align-items:center;justify-content:center;gap:8px;text-decoration:none}.btn-yellow{background:var(--yellow);color:#111}.btn-black{background:#111;color:#fff}.btn-red{background:var(--red);color:#fff}.alert{max-width:1280px;margin:0 auto 18px;border-radius:10px;padding:14px 18px;font-weight:900}.alert.ok{background:#e9ffe9;border-left:5px solid var(--green)}.alert.err{background:#fff0f0;border-left:5px solid var(--red);color:#9b111e}.stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin-top:18px}.stat{background:#fafafa;border:1px solid #eee;border-left:5px solid var(--yellow);border-radius:10px;padding:15px}.stat b{display:block;font-size:26px;font-weight:900}.stat span{font-size:11px;font-weight:900;color:#555;text-transform:uppercase}.tabs{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 16px}.tab-btn{border:1px solid #ddd;background:#fff;border-radius:999px;padding:11px 16px;font-weight:900;cursor:pointer}.tab-btn.active{background:#111;color:#ffc107;border-color:#111}.tab{display:none}.tab.active{display:block}.table-wrap{max-height:520px;overflow:auto;border:1px solid #eee;border-radius:10px}table{width:100%;border-collapse:collapse;font-size:13px}th{position:sticky;top:0;background:#111;color:#ffc107;text-align:left;padding:12px;font-size:11px;text-transform:uppercase;z-index:2}td{padding:10px 12px;border-bottom:1px solid #eee;vertical-align:top}tr:nth-child(even) td{background:#f7f7f7}.badge{display:inline-flex;border-radius:999px;padding:5px 8px;font-size:10px;font-weight:900;text-transform:uppercase}.badge.ok{background:#dff7e8;color:#137333}.badge.new{background:#fff3cd;color:#856404}.badge.warn{background:#ffe1e5;color:#9b111e}.options{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:16px 0}.option{background:#f8f8f8;border-left:4px solid var(--yellow);padding:12px;border-radius:8px;font-weight:800}.option small{display:block;color:#555;margin-top:3px;line-height:1.3}code{background:#f2f2f2;padding:2px 5px;border-radius:5px}@media(max-width:900px){.form-grid,.stats,.options{grid-template-columns:1fr}.main-content{padding:16px}}
</style></head><body><?php if(file_exists('sidebar.php')) include 'sidebar.php'; ?><div class="main-content">
<?php if($mensaje): ?><div class="alert ok"><i class="fas fa-check-circle"></i> <?=h($mensaje)?></div><?php endif; ?><?php if($error): ?><div class="alert err"><i class="fas fa-triangle-exclamation"></i> <?=h($error)?></div><?php endif; ?>
<div class="card"><h1><i class="fas fa-database"></i> Reconstruir base de usuarios desde CSV histórico</h1><p>Sube tus CSV históricos de usuarios con PC. Este paso restaura la información real del sistema: <b>RUT, nombre, sucursal, correo, MAC, nombre equipo, Windows, área, cargo y teléfono</b>. Microsoft se usará después solo para validar si el correo sigue activo.</p><form method="post" enctype="multipart/form-data"><input type="hidden" name="accion" value="comparar"><div class="form-grid"><div><label>CSV históricos de usuarios</label><input type="file" name="csvs[]" multiple accept=".csv,.txt"><small>Puedes seleccionar varios CSV a la vez. Columnas esperadas: Rut, Dv, Nombre, CCosto, Sucursal, MacAsig, Correo, Sexo, Celular, Area, Estado, Fingreso, NumeroFijo, NomEquipo, Windows, Marca.</small></div><button class="btn btn-yellow" type="submit"><i class="fas fa-upload"></i> Cargar y revisar</button><a class="btn btn-black" href="usuarios.php"><i class="fas fa-arrow-left"></i> Volver</a></div></form></div>
<?php if($preview): $stats=$preview['stats']; $acciones=$preview['acciones']; $porCorreo=array_values(array_filter($acciones,fn($a)=>$a['match']==='correo')); $porRut=array_values(array_filter($acciones,fn($a)=>$a['match']==='rut')); $nuevos=array_values(array_filter($acciones,fn($a)=>$a['match']==='nuevo')); $conflictos=array_values(array_filter($acciones,fn($a)=>!empty($a['conflicto_mac']))); ?>
<div class="card"><h1>Resumen de reconstrucción</h1><?php if(!empty($stats['errores'])): ?><div class="alert err" style="margin:0 0 14px;max-width:none"><b>Algunos archivos tuvieron problemas:</b><br><?=implode('<br>',array_map('h',$stats['errores']))?></div><?php endif; ?><div class="stats"><div class="stat"><b><?= (int)($stats['leidos']??0)?></b><span>Registros leídos</span></div><div class="stat"><b><?= (int)($stats['consolidados']??0)?></b><span>Registros consolidados</span></div><div class="stat"><b><?= (int)($stats['actualizar_correo']??0)?></b><span>Actualizan por correo</span></div><div class="stat"><b><?= (int)($stats['actualizar_rut']??0)?></b><span>Actualizan por RUT</span></div><div class="stat"><b><?= (int)($stats['crear']??0)?></b><span>Usuarios nuevos</span></div><div class="stat"><b><?= (int)($stats['reactivar']??0)?></b><span>Se reactivarán</span></div><div class="stat"><b><?= (int)($stats['con_pc']??0)?></b><span>Traen PC/MAC</span></div><div class="stat"><b><?= (int)($stats['sin_correo']??0)?></b><span>Sin correo</span></div><div class="stat"><b><?= (int)($stats['conflictos_mac']??0)?></b><span>Conflictos MAC</span></div></div><form method="post" onsubmit="return confirm('¿Aplicar restauración desde los CSV históricos? Revisa conflictos antes de continuar.');"><input type="hidden" name="accion" value="aplicar"><div class="options"><label class="option"><input type="checkbox" name="reactivar_importados" checked> Reactivar usuarios importados<small>Deja <code>bloqueado = No</code> y limpia <code>f_desvinculado</code> para usuarios que vienen en el CSV.</small></label><label class="option"><input type="checkbox" name="actualizar_pc" checked> Restaurar PC/MAC desde CSV<small>Actualiza <code>mac_asig</code>, <code>nombre_equipo</code> y <code>windows</code>. También intenta sincronizar <code>equipos</code>.</small></label><label class="option"><input type="checkbox" name="crear_nuevos" checked> Crear usuarios que no existen<small>Si no están por correo ni RUT, los crea. Si no traen RUT, usa RUT interno “Sin RUT”.</small></label><label class="option"><input type="checkbox" name="respetar_estado_desvinculado"> Respetar “Estado = Desvinculado” del CSV<small>Si lo marcas, los registros con estado desvinculado se guardan como bloqueados. Para partir de cero, déjalo desmarcado.</small></label><label class="option"><input type="checkbox" name="limpiar_mac_conflicto"> Resolver conflictos de MAC automáticamente<small>Si una MAC está en otro usuario, la quita del usuario anterior y la deja en el usuario del CSV. Si no lo marcas, esos registros se saltan.</small></label></div><button type="submit" class="btn btn-red"><i class="fas fa-rotate"></i> Aplicar restauración</button></form></div>
<div class="card"><div class="tabs"><button class="tab-btn active" onclick="openTab(event,'tabCorreo')">Actualizan por correo (<?=count($porCorreo)?>)</button><button class="tab-btn" onclick="openTab(event,'tabRut')">Actualizan por RUT (<?=count($porRut)?>)</button><button class="tab-btn" onclick="openTab(event,'tabNuevos')">Nuevos (<?=count($nuevos)?>)</button><button class="tab-btn" onclick="openTab(event,'tabConflictos')">Conflictos MAC (<?=count($conflictos)?>)</button></div>
<?php function renderTabla($items,$tipo){ echo '<div class="table-wrap"><table><thead><tr><th>Acción</th><th>Nombre CSV</th><th>Correo CSV</th><th>RUT CSV</th><th>Sucursal CSV</th><th>PC/MAC CSV</th><th>Existente</th><th>Archivo</th></tr></thead><tbody>'; if(!$items) echo '<tr><td colspan="8">Sin resultados.</td></tr>'; foreach($items as $a){ $r=$a['csv']; $e=$a['existente']; $conf=$a['conflicto_mac']; $cls=$tipo==='new'?'new':($conf?'warn':'ok'); $label=$tipo==='new'?'Crear':($a['match']==='correo'?'Actualizar correo':'Actualizar RUT'); echo '<tr><td><span class="badge '.$cls.'">'.h($label).'</span></td><td><b>'.h($r['nombre']).'</b></td><td>'.h($r['correo']).'</td><td>'.h($r['rut'].($r['dv']!==''?'-'.$r['dv']:'')).'</td><td>'.h($r['sucursal']).'</td><td>'.h($r['nombre_equipo']).'<br><small>'.h($r['mac_asig']).'</small></td><td>'; if($e) echo '<b>'.h($e['nombre']??'').'</b><br><small>'.h(($e['correo']??'').' · '.($e['sucursal']??'')).'</small>'; else echo 'No existe'; if($conf) echo '<br><span class="badge warn">MAC en '.h($conf['nombre']??'otro usuario').'</span>'; echo '</td><td><small>'.h($r['archivo_origen']).'</small></td></tr>'; } echo '</tbody></table></div>'; } ?>
<div id="tabCorreo" class="tab active"><?php renderTabla($porCorreo,'upd'); ?></div><div id="tabRut" class="tab"><?php renderTabla($porRut,'upd'); ?></div><div id="tabNuevos" class="tab"><?php renderTabla($nuevos,'new'); ?></div><div id="tabConflictos" class="tab"><?php renderTabla($conflictos,'conf'); ?></div></div><?php endif; ?></div><script>function openTab(evt,id){document.querySelectorAll('.tab').forEach(t=>t.classList.remove('active'));document.querySelectorAll('.tab-btn').forEach(b=>b.classList.remove('active'));document.getElementById(id).classList.add('active');evt.currentTarget.classList.add('active');}</script></body></html>
