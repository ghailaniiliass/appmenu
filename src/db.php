<?php
declare(strict_types=1);
require_once __DIR__.'/env.php';
function dbDriver(): string {
    static $driver;
    if ($driver) return $driver;
    $url = getenv('DATABASE_URL') ?: '';
    if (str_starts_with($url, 'mysql://')) return $driver = 'mysql';
    if (str_starts_with($url, 'postgres://') || str_starts_with($url, 'postgresql://')) return $driver = 'pgsql';
    return $driver = 'sqlite';
}
function dbSchema(): string {
    $schema = (string)(getenv('DB_SCHEMA') ?: '');
    $url = getenv('DATABASE_URL') ?: '';
    if ($schema === '' && (str_starts_with($url, 'postgres://') || str_starts_with($url, 'postgresql://'))) {
        parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);
        $schema = (string)($query['schema'] ?? '');
    }
    return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $schema) === 1 ? $schema : 'public';
}
function db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    $url = getenv('DATABASE_URL') ?: '';
    if (str_starts_with($url, 'mysql://')) {
        $p=parse_url($url); $dsn='mysql:host='.($p['host']??'127.0.0.1').';port='.($p['port']??3306).';dbname='.ltrim($p['path']??'/omega3','/').';charset=utf8mb4';
        $pdo=new PDO($dsn,rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    } elseif (str_starts_with($url, 'postgres://') || str_starts_with($url, 'postgresql://')) {
        // Supabase/PostgreSQL: DATABASE_URL=postgres://user:pass@host:5432/db?sslmode=require&schema=omega3
        $p=parse_url($url); parse_str((string)($p['query']??''),$q);
        $sslmode=(string)($q['sslmode']??'require');
        if (!in_array($sslmode,['disable','allow','prefer','require','verify-ca','verify-full'],true)) $sslmode='require';
        $dsn='pgsql:host='.($p['host']??'127.0.0.1').';port='.($p['port']??5432).';dbname='.ltrim($p['path']??'/postgres','/').';sslmode='.$sslmode;
        $pdo=new PDO($dsn,rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>15]);
        $pdo->exec("SET TIME ZONE 'UTC'");
        if (dbSchema() !== 'public') $pdo->exec('SET search_path TO "'.dbSchema().'"');
    } elseif (str_starts_with($url, 'sqlite://')) {
        $pdo=new PDO('sqlite:'.substr($url,9),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    } else {
        $path=dirname(__DIR__).'/storage/omega.sqlite'; $previousUmask=umask(0077); try{$pdo=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}finally{umask($previousUmask);}
    }
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') $pdo->exec('PRAGMA foreign_keys = ON');
    elseif ($driver === 'mysql') $pdo->exec("SET time_zone = '+00:00'");
    schema($pdo);
    return $pdo;
}
function schema(PDO $p): void {
    $driver=$p->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sqlite=$driver==='sqlite';
    if ($sqlite) {
        $p->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL,email TEXT NOT NULL UNIQUE,password TEXT NOT NULL,role TEXT NOT NULL CHECK(role IN (\'admin\',\'cashier\')),active INTEGER NOT NULL DEFAULT 1,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS categories (id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL UNIQUE,sort_order INTEGER NOT NULL DEFAULT 0,active INTEGER NOT NULL DEFAULT 1)');
        $p->exec('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY AUTOINCREMENT,category_id INTEGER NOT NULL REFERENCES categories(id),name TEXT NOT NULL,price INTEGER NOT NULL CHECK(price >= 0),description TEXT NOT NULL DEFAULT \'\',ingredients TEXT NOT NULL DEFAULT \'\',image_path TEXT,available INTEGER NOT NULL DEFAULT 1,sort_order INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS restaurant_tables (id INTEGER PRIMARY KEY AUTOINCREMENT,number INTEGER NOT NULL UNIQUE,active INTEGER NOT NULL DEFAULT 1)');
        $p->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY AUTOINCREMENT,order_number TEXT NOT NULL UNIQUE,table_id INTEGER NOT NULL REFERENCES restaurant_tables(id),table_number INTEGER NOT NULL,status TEXT NOT NULL DEFAULT \'pending\' CHECK(status IN (\'pending\',\'validated\',\'paid\')),total INTEGER NOT NULL,idempotency_key TEXT NOT NULL UNIQUE,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS order_items (id INTEGER PRIMARY KEY AUTOINCREMENT,order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,product_id INTEGER,name TEXT NOT NULL,quantity INTEGER NOT NULL CHECK(quantity > 0),unit_price INTEGER NOT NULL CHECK(unit_price >= 0),line_total INTEGER NOT NULL)');
        $p->exec('CREATE INDEX IF NOT EXISTS orders_status_created_idx ON orders(status, created_at DESC)');
        $p->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY,value TEXT NOT NULL)');
    } elseif ($driver === 'pgsql') {
        // PostgreSQL / Supabase. Booleans are SMALLINT so the existing "active=1"
        // filters keep working identically across SQLite, MySQL and PostgreSQL.
        $p->exec('CREATE TABLE IF NOT EXISTS users (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,name VARCHAR(120) NOT NULL,email VARCHAR(190) NOT NULL UNIQUE,password VARCHAR(255) NOT NULL,role VARCHAR(16) NOT NULL CHECK(role IN (\'admin\',\'cashier\')),active SMALLINT NOT NULL DEFAULT 1,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS categories (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,name VARCHAR(120) NOT NULL UNIQUE,sort_order INT NOT NULL DEFAULT 0,active SMALLINT NOT NULL DEFAULT 1)');
        $p->exec('CREATE TABLE IF NOT EXISTS products (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,category_id BIGINT NOT NULL REFERENCES categories(id),name VARCHAR(180) NOT NULL,price INT NOT NULL CHECK(price >= 0),description TEXT NOT NULL DEFAULT \'\',ingredients TEXT NOT NULL DEFAULT \'\',image_path VARCHAR(255) NULL,available SMALLINT NOT NULL DEFAULT 1,sort_order INT NOT NULL DEFAULT 0,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS restaurant_tables (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,number INT NOT NULL UNIQUE,active SMALLINT NOT NULL DEFAULT 1)');
        $p->exec('CREATE TABLE IF NOT EXISTS orders (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,order_number VARCHAR(32) NOT NULL UNIQUE,table_id BIGINT NOT NULL REFERENCES restaurant_tables(id),table_number INT NOT NULL,status VARCHAR(16) NOT NULL DEFAULT \'pending\' CHECK(status IN (\'pending\',\'validated\',\'paid\')),total BIGINT NOT NULL,idempotency_key VARCHAR(64) NOT NULL UNIQUE,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $p->exec('CREATE TABLE IF NOT EXISTS order_items (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,product_id BIGINT NULL,name VARCHAR(180) NOT NULL,quantity INT NOT NULL CHECK(quantity > 0),unit_price INT NOT NULL CHECK(unit_price >= 0),line_total BIGINT NOT NULL)');
        $p->exec('CREATE INDEX IF NOT EXISTS orders_status_created_idx ON orders(status, created_at DESC)');
        $p->exec('CREATE TABLE IF NOT EXISTS settings (key VARCHAR(120) PRIMARY KEY,value TEXT NOT NULL)');
    } else {
        $p->exec("CREATE TABLE IF NOT EXISTS users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL,email VARCHAR(190) NOT NULL UNIQUE,password VARCHAR(255) NOT NULL,role ENUM('admin','cashier') NOT NULL,active BOOLEAN NOT NULL DEFAULT 1,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS categories (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL UNIQUE,sort_order INT NOT NULL DEFAULT 0,active BOOLEAN NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS products (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,category_id BIGINT UNSIGNED NOT NULL,name VARCHAR(180) NOT NULL,price INT UNSIGNED NOT NULL,description TEXT NOT NULL,ingredients TEXT NOT NULL,image_path VARCHAR(255) NULL,available BOOLEAN NOT NULL DEFAULT 1,sort_order INT NOT NULL DEFAULT 0,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,CONSTRAINT products_category_fk FOREIGN KEY(category_id) REFERENCES categories(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS restaurant_tables (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,number INT UNSIGNED NOT NULL UNIQUE,active BOOLEAN NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS orders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_number VARCHAR(24) NOT NULL UNIQUE,table_id BIGINT UNSIGNED NOT NULL,table_number INT UNSIGNED NOT NULL,status ENUM('pending','validated','paid') NOT NULL DEFAULT 'pending',total BIGINT UNSIGNED NOT NULL,idempotency_key CHAR(36) NOT NULL UNIQUE,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,INDEX orders_status_created_idx(status,created_at),CONSTRAINT orders_table_fk FOREIGN KEY(table_id) REFERENCES restaurant_tables(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec('CREATE TABLE IF NOT EXISTS order_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED NOT NULL,product_id BIGINT UNSIGNED NULL,name VARCHAR(180) NOT NULL,quantity INT UNSIGNED NOT NULL,unit_price INT UNSIGNED NOT NULL,line_total BIGINT UNSIGNED NOT NULL,CONSTRAINT order_items_order_fk FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $p->exec('CREATE TABLE IF NOT EXISTS settings (`key` VARCHAR(120) PRIMARY KEY,value TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    // Serverless-friendly storage: uploaded photos and database sessions survive
    // without a writable disk, so the app also runs on Vercel/Supabase.
    $p->exec('CREATE TABLE IF NOT EXISTS product_images (filename VARCHAR(80) PRIMARY KEY,mime VARCHAR(60) NOT NULL,data TEXT NOT NULL,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $p->exec('CREATE TABLE IF NOT EXISTS sessions (id VARCHAR(128) PRIMARY KEY,data TEXT NOT NULL,expires_at BIGINT NOT NULL)');
    if ((int)$p->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0) seedMenu($p);
    if ((int)$p->query('SELECT COUNT(*) FROM restaurant_tables')->fetchColumn() === 0) {
        $s=$p->prepare('INSERT INTO restaurant_tables(number,active) VALUES(?,1)'); for($i=1;$i<=12;$i++) $s->execute([$i]);
    }
    // Apply bundled illustrative WebP artwork once to seeded menu items, without
    // overwriting a restaurant photo or any previously edited product image.
    $keyColumn=$driver==='mysql'?'`key`':($driver==='pgsql'?'"key"':'key');
    $assetVersion=$p->query("SELECT value FROM settings WHERE $keyColumn='illustrative_food_assets_v1'")->fetchColumn();
    if (!$assetVersion) {
        $artwork=['Soupe de poisson'=>'soupe-de-poisson.webp','Soupe OMEGA3'=>'soupe-omega3.webp','Soupe Royale'=>'soupe-royale.webp','Almejas Marinee'=>'almejas-marinee.webp','Concha Fina'=>'concha-fina.webp','Croquette Poisson'=>'croquette-poisson.webp','Croquette Pulpo'=>'croquette-pulpo.webp','Salade Verte'=>'salade-verte.webp','Salade Russe'=>'salade-russe.webp','Salade Mixte'=>'salade-mixte.webp'];
        $update=$p->prepare('UPDATE products SET image_path=? WHERE name=? AND image_path IS NULL');
        foreach($artwork as $name=>$file)if(is_file(dirname(__DIR__).'/public/assets/products/'.$file))$update->execute(['/assets/products/'.$file,$name]);
        $set=$p->prepare("INSERT INTO settings($keyColumn,value) VALUES(?,?)");$set->execute(['illustrative_food_assets_v1',gmdate('c')]);
    }
    $email=getenv('ADMIN_EMAIL')?:'admin@omega3cabo.ma';
    $password=getenv('ADMIN_PASSWORD')?:'Omega3Cabo!2026';
    $adminPassword=getenv('ADMIN_PASSWORD')?:'';
    if (getenv('APP_ENV') === 'production' && (strlen($adminPassword)<16 || in_array($adminPassword,['CHANGE_ME_BEFORE_DEPLOY','Omega3Cabo!2026'],true))) { throw new RuntimeException('Configurez ADMIN_PASSWORD avec un secret propre à l’établissement (16 caractères minimum) avant la mise en production.'); }
    $s=$p->prepare('SELECT id FROM users WHERE email=?'); $s->execute([$email]);
    if (!$s->fetch()) { $s=$p->prepare('INSERT INTO users(name,email,password,role,active) VALUES(?,?,?,?,1)'); $s->execute(['Administrateur',$email,password_hash($password,PASSWORD_DEFAULT),'admin']); }
}
function seedMenu(PDO $p): void {
    $menu=[
    'ENTRÉES'=>[['Soupe de poisson',30],['Soupe OMEGA3',50],['Soupe Royale',100],['Almejas Marinee',70],['Concha Fina',50],['Croquette Poisson',30],['Croquette Pulpo',35]],
    'LES SALADES'=>[['Salade Verte',30],['Salade Russe',40],['Salade Mixte',40],['Salade Fruits de mer',50],['Salade Pulpe',40],['Avocat Crevette',60],['Salade Saumon',60],['Salade OMEGA3',70],['Mollusques (Huître), par pièce',15]],
    'CAZUELAS'=>[['Crevette Pilpil',70],['Oeuf de poisson',70],['Pulpe',80],['Lotte (Rape)',120],['Tajine Mixte',80],['Tajine OMEGA3',120],['Tajine Royale',160]],
    'LES PÂTES'=>[['Lasagne Fruit de mer',45],['Emincé Poulet',70],['Tagliatelles',70],['Pennes',70]],
    'RACIONES'=>[['Crevette',90],['Calamar',80],['Puntillas',80],['Pulpe / Brasa / Gallega',80],['Brochette Espadon',70],['Brochette Lotte',100]],
    'FRITUR'=>[['1P',90],['2P',170],['3P',240]],'GRILL'=>[['1P',100],['2P',180],['3P',250]],'GRILL OMEGA3'=>[['1P',150],['2P',270],['3/4 P',350]]];
    $cs=$p->prepare('INSERT INTO categories(name,sort_order,active) VALUES(?,?,1)'); $ps=$p->prepare('INSERT INTO products(category_id,name,price,description,ingredients,available,sort_order) VALUES(?,?,?,\'\',\'\',1,?)');
    $n=0; foreach($menu as $name=>$items){$cs->execute([$name,$n++]);$id=(int)$p->lastInsertId();foreach($items as [$title,$price]){$ps->execute([$id,$title,$price,$n++]);}}
}
