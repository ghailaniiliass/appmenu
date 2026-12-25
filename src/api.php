<?php
declare(strict_types=1);
require_once __DIR__.'/db.php';
require_once __DIR__.'/uploads.php';
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
// Photos publiques servies depuis la base, sans ouvrir de session (ni verrou).
if(preg_match('#^/uploads/([a-f0-9]{40}\.(?:jpg|png|webp))$#',(string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH),$uploadMatch))stored_image_serve($uploadMatch[1]);
require_once __DIR__.'/session.php';
start_app_session();
function probeDatabaseHosts(): array {
    $url=(string)(getenv('DATABASE_URL')?:''); $parts=parse_url($url)?:[];
    $user=rawurldecode((string)($parts['user']??'')); $pass=rawurldecode((string)($parts['pass']??''));
    $db=ltrim((string)($parts['path']??'/postgres'),'/'); $current=(string)($parts['host']??'');
    $candidates=array_values(array_unique(array_filter([
        $current,
        'aws-1-eu-west-1.pooler.supabase.com',
        'aws-0-eu-west-1.pooler.supabase.com',
        'aws-1-eu-central-1.pooler.supabase.com',
        'aws-0-eu-central-1.pooler.supabase.com',
    ])));
    $results=[];
    foreach ($candidates as $host) {
        $started=microtime(true);
        try {
            $probe=new PDO('pgsql:host='.$host.';port=5432;dbname='.$db.';sslmode=require;connect_timeout=4',$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>4]);
            $probe->query('SELECT 1');
            $results[$host]='ok';
        } catch (Throwable $e) {
            $results[$host]=$e->getMessage();
        }
        $results[$host.' (ms)']=(int)round((microtime(true)-$started)*1000);
    }
    return $results;
}
function appHealth(): never {
    $report=['status'=>'ok','app'=>'omega3-cabo-pos','database'=>dbDriver(),'php'=>PHP_VERSION];
    try { db()->query('SELECT 1'); $report['db_connection']='ok'; }
    catch (Throwable $e) {
        $report['status']='degraded'; $report['db_connection']='failed';
        error_log('[omega3] health db: '.$e->getMessage());
        if (getenv('APP_DEBUG')==='true') $report['db_error']=$e->getMessage();
    }
    $report['session']=isset($_SESSION)&&is_array($_SESSION)?'active':'inactive';
    if (getenv('APP_DEBUG')==='true') {
        $report['request']=['uri'=>$_SERVER['REQUEST_URI']??null,'query'=>$_GET];
        $report['drivers']=PDO::getAvailableDrivers();
        $report['tmp_writable']=is_writable(sys_get_temp_dir());
        if ($report['db_connection'] !== 'ok') $report['db_probe']=probeDatabaseHosts();
    }
    out($report);
}
function out(mixed $data,int $status=200): never {http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function body(): array {$v=json_decode(file_get_contents('php://input'),true);if(!is_array($v))out(['error'=>'Corps JSON invalide.'],400);return $v;}
function requireRole(array $roles): array { $u=$_SESSION['user']??null;if(!$u||!in_array($u['role'],$roles,true))out(['error'=>'Authentification requise.'],401);$s=db()->prepare('SELECT active FROM users WHERE id=?');$s->execute([(int)$u['id']]);if(!(int)$s->fetchColumn()){$_SESSION=[];session_destroy();out(['error'=>'Compte désactivé.'],401);}if($_SERVER['REQUEST_METHOD']!=='GET'&&!hash_equals($_SESSION['csrf']??'',$_SERVER['HTTP_X_CSRF_TOKEN']??''))out(['error'=>'Jeton de sécurité expiré. Rechargez la page.'],419);return $u;}
function productPublic(array $p): array {return $p;}
function orderDetail(PDO $p,int $id): array|false {$s=$p->prepare('SELECT o.*,r.number AS current_table FROM orders o JOIN restaurant_tables r ON r.id=o.table_id WHERE o.id=?');$s->execute([$id]);$o=$s->fetch();if(!$o)return false;$s=$p->prepare('SELECT product_id,name,quantity,unit_price,line_total FROM order_items WHERE order_id=? ORDER BY id');$s->execute([$id]);$o['items']=$s->fetchAll();return $o;}
if((string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)==='/api/health')appHealth();
try {$p=db();$method=$_SERVER['REQUEST_METHOD'];$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);

if($path==='/api/menu'&&$method==='GET'){
 $categories=$p->query('SELECT id,name,sort_order FROM categories WHERE active=1 ORDER BY sort_order,id')->fetchAll();$products=$p->query('SELECT p.id,p.category_id,p.name,p.price,p.description,p.ingredients,p.image_path,p.available,p.sort_order FROM products p JOIN categories c ON c.id=p.category_id WHERE c.active=1 AND p.available=1 ORDER BY c.sort_order,p.sort_order,p.id')->fetchAll();$tables=$p->query('SELECT id,number FROM restaurant_tables WHERE active=1 ORDER BY number')->fetchAll();out(['categories'=>$categories,'products'=>$products,'tables'=>$tables,'currency'=>'DH']);
}
if($path==='/api/login'&&$method==='POST'){$v=body();$s=$p->prepare('SELECT id,name,email,password,role,active FROM users WHERE email=?');$s->execute([strtolower(trim((string)($v['email']??'')))]);$u=$s->fetch();if(!$u||!(int)$u['active']||!password_verify((string)($v['password']??''),$u['password']))out(['error'=>'Identifiants incorrects.'],401);session_regenerate_id(true);$_SESSION['user']=['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role']];$_SESSION['csrf']=bin2hex(random_bytes(32));out(['user'=>$_SESSION['user'],'csrf'=>$_SESSION['csrf']]);}
if($path==='/api/logout'&&$method==='POST'){requireRole(['admin','cashier']);$_SESSION=[];session_destroy();out(['ok'=>true]);}
if($path==='/api/me'&&$method==='GET'){if(!isset($_SESSION['user']))out(['user'=>null]);out(['user'=>$_SESSION['user'],'csrf'=>$_SESSION['csrf']??'']);}
if($path==='/api/orders'&&$method==='POST'){
 $v=body();$key=(string)($_SERVER['HTTP_IDEMPOTENCY_KEY']??'');if(!preg_match('/^[0-9a-f-]{36}$/i',$key))out(['error'=>'Clé de commande invalide.'],422);
 $items=$v['items']??[];$table=(int)($v['table_id']??0);if(!$table||!is_array($items)||!count($items)||count($items)>80)out(['error'=>'Choisissez une table et ajoutez au moins un plat.'],422);
 $t=$p->prepare('SELECT id,number FROM restaurant_tables WHERE id=? AND active=1');$t->execute([$table]);$tableRow=$t->fetch();if(!$tableRow)out(['error'=>'Cette table n’est plus disponible.'],422);
 // Retourne le reçu existant lors d'une répétition réseau, sans créer de doublon.
 $s=$p->prepare('SELECT id FROM orders WHERE idempotency_key=?');$s->execute([$key]);if($old=$s->fetch())out(['order'=>orderDetail($p,(int)$old['id']),'duplicate'=>true]);
 $clean=[];$total=0;foreach($items as $i){$id=(int)($i['product_id']??0);$qty=(int)($i['quantity']??0);if($qty<1||$qty>50)out(['error'=>'Quantité invalide.'],422);$s=$p->prepare('SELECT id,name,price FROM products WHERE id=? AND available=1');$s->execute([$id]);$product=$s->fetch();if(!$product)out(['error'=>'Un plat du panier n’est plus disponible. Actualisez le menu.'],409);if(isset($clean[$id]))$qty+=$clean[$id]['quantity'];$clean[$id]=['product'=>$product,'quantity'=>$qty];}foreach($clean as &$lineItem){if($lineItem['quantity']>50)out(['error'=>'Quantité maximale dépassée pour un plat.'],422);$lineItem['line']=(int)$lineItem['product']['price']*$lineItem['quantity'];$total+=$lineItem['line'];}unset($lineItem);
 try {$p->beginTransaction();$stamp=gmdate('ymdHi');$s=$p->prepare("INSERT INTO orders(order_number,table_id,table_number,status,total,idempotency_key) VALUES(?,?,?,'pending',?,?)");$s->execute(['O'.$stamp.'-'.str_pad((string)random_int(1,9999),4,'0',STR_PAD_LEFT),$table,(int)$tableRow['number'],$total,$key]);$id=(int)$p->lastInsertId();$ins=$p->prepare('INSERT INTO order_items(order_id,product_id,name,quantity,unit_price,line_total) VALUES(?,?,?,?,?,?)');foreach($clean as $x)$ins->execute([$id,$x['product']['id'],$x['product']['name'],$x['quantity'],$x['product']['price'],$x['line']]);$p->commit();out(['order'=>orderDetail($p,$id),'duplicate'=>false],201);
 }catch(PDOException $e){if($p->inTransaction())$p->rollBack();if(str_contains(strtolower($e->getMessage()),'unique')||str_contains(strtolower($e->getMessage()),'duplicate')){$s=$p->prepare('SELECT id FROM orders WHERE idempotency_key=?');$s->execute([$key]);if($old=$s->fetch())out(['order'=>orderDetail($p,(int)$old['id']),'duplicate'=>true]);}throw $e;}
}
if($path==='/api/orders'&&$method==='GET'){$u=requireRole(['admin','cashier']);$after=max(0,(int)($_GET['after']??0));$limit=min(200,max(1,(int)($_GET['limit']??100)));$q=$p->prepare('SELECT id FROM orders WHERE id>? ORDER BY id DESC LIMIT '.$limit);$q->execute([$after]);$ids=array_reverse(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)));$orders=[];foreach($ids as $id)$orders[]=orderDetail($p,$id);out(['orders'=>$orders,'latest_id'=>$ids?max($ids):$after]);}
if(preg_match('#^/api/orders/(\d+)/status$#',$path,$m)&&$method==='PATCH'){$u=requireRole(['admin','cashier']);$v=body();$next=(string)($v['status']??'');$transitions=['pending'=>'validated','validated'=>'paid'];if(!in_array($next,['validated','paid'],true))out(['error'=>'Statut invalide.'],422);$p->beginTransaction();$s=$p->prepare('SELECT status FROM orders WHERE id=?');$s->execute([(int)$m[1]]);$old=$s->fetchColumn();if(!$old){$p->rollBack();out(['error'=>'Commande introuvable.'],404);}if(($transitions[$old]??null)!==$next){$p->rollBack();out(['error'=>'Transition de statut non autorisée. Actualisez les commandes.'],409);}$s=$p->prepare('UPDATE orders SET status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');$s->execute([$next,(int)$m[1]]);$p->commit();out(['order'=>orderDetail($p,(int)$m[1])]);}
if($path==='/api/admin/products'&&$method==='POST'){$u=requireRole(['admin']);$v=body();$id=(int)($v['id']??0);$cat=(int)($v['category_id']??0);$name=trim((string)($v['name']??''));$price=filter_var($v['price']??null,FILTER_VALIDATE_INT);if(!$cat||!$name||mb_strlen($name)>180||$price===false||$price<0)out(['error'=>'Nom, catégorie et prix en DH valides obligatoires.'],422);$desc=trim((string)($v['description']??''));$ingredients=trim((string)($v['ingredients']??''));$avail=empty($v['available'])?0:1;$sort=(int)($v['sort_order']??0);$s=$p->prepare('SELECT id FROM categories WHERE id=? AND active=1');$s->execute([$cat]);if(!$s->fetch())out(['error'=>'Catégorie introuvable.'],422);if($id){$s=$p->prepare('UPDATE products SET category_id=?,name=?,price=?,description=?,ingredients=?,available=?,sort_order=? WHERE id=?');$s->execute([$cat,$name,$price,$desc,$ingredients,$avail,$sort,$id]);}else{$s=$p->prepare('INSERT INTO products(category_id,name,price,description,ingredients,available,sort_order) VALUES(?,?,?,?,?,?,?)');$s->execute([$cat,$name,$price,$desc,$ingredients,$avail,$sort]);$id=(int)$p->lastInsertId();}out(['product_id'=>$id]);}
if(preg_match('#^/api/admin/products/(\d+)/image$#',$path,$m)&&$method==='POST'){$u=requireRole(['admin']);if(empty($_FILES['image'])||$_FILES['image']['error']!==UPLOAD_ERR_OK)out(['error'=>'Sélectionnez une photo valide.'],422);$f=$_FILES['image'];if($f['size']>8*1024*1024)out(['error'=>'Image limitée à 8 Mo.'],422);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;if(!$ext||!@getimagesize($f['tmp_name']))out(['error'=>'Formats autorisés : JPG, PNG, WebP.'],422);$dir=dirname(__DIR__).'/storage/uploads';$filename=bin2hex(random_bytes(20)).'.'.$ext;$bytes=file_get_contents($f['tmp_name']);if($bytes===false||$bytes==='')out(['error'=>'Téléversement impossible. Réessayez avec une autre photo.'],500);if(!is_dir($dir))@mkdir($dir,0750,true);if(is_dir($dir)&&is_writable($dir))@move_uploaded_file($f['tmp_name'],$dir.'/'.$filename);try{stored_image_save($p,$filename,(string)$mime,$bytes);}catch(Throwable $e){if($bytes!=='' && !is_file($dir.'/'.$filename))out(['error'=>'Enregistrement de la photo impossible.'],500);}$path='/uploads/'.$filename;$s=$p->prepare('UPDATE products SET image_path=? WHERE id=?');$s->execute([$path,(int)$m[1]]);out(['image_path'=>$path]);}
if(preg_match('#^/api/admin/products/(\d+)$#',$path,$m)&&$method==='DELETE'){$u=requireRole(['admin']);$s=$p->prepare('UPDATE products SET available=0 WHERE id=?');$s->execute([(int)$m[1]]);out(['ok'=>true]);}
if($path==='/api/admin/categories'&&$method==='POST'){$u=requireRole(['admin']);$v=body();$name=trim((string)($v['name']??''));if(!$name||mb_strlen($name)>120)out(['error'=>'Saisissez un nom de catégorie.'],422);$sort=(int)($v['sort_order']??99);if(!empty($v['id'])){$s=$p->prepare('UPDATE categories SET name=?,sort_order=? WHERE id=?');$s->execute([$name,$sort,(int)$v['id']]);}else{$s=$p->prepare('INSERT INTO categories(name,sort_order,active) VALUES(?,?,1)');$s->execute([$name,$sort]);}out(['ok'=>true]);}
if(preg_match('#^/api/admin/categories/(\d+)$#',$path,$m)&&$method==='DELETE'){$u=requireRole(['admin']);$s=$p->prepare('SELECT COUNT(*) FROM products WHERE category_id=?');$s->execute([(int)$m[1]]);if((int)$s->fetchColumn())out(['error'=>'Catégorie non vide : déplacez ou désactivez ses produits avant.'],409);$s=$p->prepare('UPDATE categories SET active=0 WHERE id=?');$s->execute([(int)$m[1]]);out(['ok'=>true]);}
if($path==='/api/admin/tables'&&$method==='POST'){$u=requireRole(['admin']);$v=body();$num=filter_var($v['number']??null,FILTER_VALIDATE_INT);if(!$num||$num>999)out(['error'=>'Numéro de table invalide.'],422);if(!empty($v['id'])){$s=$p->prepare('UPDATE restaurant_tables SET number=?,active=? WHERE id=?');$s->execute([$num,empty($v['active'])?0:1,(int)$v['id']]);}else{$s=$p->prepare('INSERT INTO restaurant_tables(number,active) VALUES(?,1)');$s->execute([$num]);}out(['ok'=>true]);}
if(preg_match('#^/api/admin/tables/(\d+)$#',$path,$m)&&$method==='DELETE'){$u=requireRole(['admin']);$s=$p->prepare('UPDATE restaurant_tables SET active=0 WHERE id=?');$s->execute([(int)$m[1]]);out(['ok'=>true]);}
if($path==='/api/admin/data'&&$method==='GET'){$u=requireRole(['admin']);out(['categories'=>$p->query('SELECT * FROM categories ORDER BY sort_order,id')->fetchAll(),'products'=>$p->query('SELECT p.*,c.name AS category_name FROM products p JOIN categories c ON c.id=p.category_id ORDER BY c.sort_order,p.sort_order,p.id')->fetchAll(),'tables'=>$p->query('SELECT * FROM restaurant_tables ORDER BY number')->fetchAll(),'users'=>$p->query('SELECT id,name,email,role,active FROM users ORDER BY role,name')->fetchAll(),'user'=>$u]);}
if($path==='/api/admin/users'&&$method==='POST'){$u=requireRole(['admin']);$v=body();$id=(int)($v['id']??0);$name=trim((string)($v['name']??''));$email=strtolower(trim((string)($v['email']??'')));$password=(string)($v['password']??'');$active=empty($v['active'])?0:1;if(!$name||mb_strlen($name)>120||!filter_var($email,FILTER_VALIDATE_EMAIL)||mb_strlen($email)>190)out(['error'=>'Nom et adresse e-mail valides obligatoires.'],422);if(!$id&&strlen($password)<12)out(['error'=>'Choisissez un mot de passe temporaire de 12 caractères minimum.'],422);if($id&&(int)$u['id']===$id&&!$active)out(['error'=>'Vous ne pouvez pas désactiver votre propre compte.'],422);try{if($id){$s=$p->prepare('UPDATE users SET name=?,email=?,active=?'.($password!==''?',password=?':'').' WHERE id=? AND role=\'cashier\'');$args=[$name,$email,$active];if($password!==''){if(strlen($password)<12)out(['error'=>'Le nouveau mot de passe doit compter au moins 12 caractères.'],422);$args[]=password_hash($password,PASSWORD_DEFAULT);}$args[]=$id;$s->execute($args);if(!$s->rowCount()){$s=$p->prepare('SELECT id FROM users WHERE id=? AND role=\'cashier\'');$s->execute([$id]);if(!$s->fetch())out(['error'=>'Compte caisse introuvable.'],404);}}else{$s=$p->prepare('INSERT INTO users(name,email,password,role,active) VALUES(?,?,?,\'cashier\',?)');$s->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$active]);}}catch(PDOException $e){if(str_contains(strtolower($e->getMessage()),'unique')||str_contains(strtolower($e->getMessage()),'duplicate'))out(['error'=>'Cette adresse e-mail est déjà utilisée.'],409);throw $e;}out(['ok'=>true]);}
if($path==='/api/admin/password'&&$method==='POST'){$u=requireRole(['admin']);$v=body();$old=(string)($v['current_password']??'');$new=(string)($v['new_password']??'');$s=$p->prepare('SELECT password FROM users WHERE id=?');$s->execute([$u['id']]);if(!password_verify($old,(string)$s->fetchColumn()))out(['error'=>'Mot de passe actuel incorrect.'],401);if(strlen($new)<12)out(['error'=>'Choisissez au moins 12 caractères.'],422);$s=$p->prepare('UPDATE users SET password=? WHERE id=?');$s->execute([password_hash($new,PASSWORD_DEFAULT),$u['id']]);out(['ok'=>true]);}
out(['error'=>'Route introuvable.'],404);
}catch(Throwable $e){error_log('[omega3] '.$e->getMessage());$failure=['error'=>'Erreur serveur. Réessayez ou contactez le responsable.'];if(getenv('APP_DEBUG')==='true'){$failure['debug']=get_class($e).': '.$e->getMessage();}out($failure,500);}
