/**
 * Dev/preview adapter only: Node serves the responsive web UI and reverse-proxies
 * same-origin /api and /uploads requests to the dependency-free PHP/PDO API.
 * In production, use the PHP front controller behind TLS/reverse-proxy instead.
 */
import { createServer } from 'node:http';
import { spawn } from 'node:child_process';
import { createReadStream, existsSync, statSync } from 'node:fs';
import { dirname, extname, join, normalize, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
// Le pont de développement vit dans tools/ pour que Vercel ne le prenne pas pour
// l'entrée serveur du projet (seule la fonction PHP api/index.php sert l'API).
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const php=process.env.PHP_BINARY||'php';
const backendPort=Number(process.env.PHP_PORT||8117);
const backend=spawn(php,['-d','opcache.enable=0','-d','opcache.enable_cli=0','-S',`127.0.0.1:${backendPort}`,'-t','public','public/router.php'],{cwd:root,stdio:'inherit',env:{...process.env,SESSION_SECURE:process.env.SESSION_SECURE||'false'}});
backend.on('error',e=>{console.error(`PHP API could not start: ${e.message}. Set PHP_BINARY to PHP 8.1+.`);process.exitCode=1});
const types={'.html':'text/html; charset=utf-8','.js':'text/javascript; charset=utf-8','.css':'text/css; charset=utf-8','.svg':'image/svg+xml','.webmanifest':'application/manifest+json','.woff2':'font/woff2','.jpg':'image/jpeg','.jpeg':'image/jpeg','.png':'image/png','.webp':'image/webp'};
const server=createServer((req,res)=>{
 let url;try{url=new URL(req.url,'http://localhost')}catch{res.writeHead(400);res.end('Bad request');return}let pathname;try{pathname=decodeURIComponent(url.pathname)}catch{res.writeHead(400);res.end('Bad request');return}
 if(pathname.startsWith('/api/')||/^\/uploads\/[a-f0-9]{40}\.(jpg|png|webp)$/.test(pathname)){
   import('node:http').then(({request})=>{const up=request({hostname:'127.0.0.1',port:backendPort,path:url.pathname+url.search,method:req.method,headers:{...req.headers,host:`127.0.0.1:${backendPort}`}},r=>{res.writeHead(r.statusCode||502,r.headers);r.pipe(res)});up.on('error',e=>{if(!res.headersSent){res.writeHead(502,{'Content-Type':'application/json'});res.end(JSON.stringify({error:'API indisponible. Réessayez dans un instant.'}))}});req.pipe(up)});return;
 }
 const routes={'/':'/index.html','/menu':'/index.html','/caisse':'/caisse.html','/admin':'/admin.html'};pathname=routes[pathname]||pathname;
 const file=resolve(join(root,'public',normalize(pathname).replace(/^([/\\])+/,'')));
 if(!file.startsWith(resolve(root,'public')+sep)||!existsSync(file)||!statSync(file).isFile()){res.writeHead(404,{'Content-Type':'text/html; charset=utf-8'});createReadStream(join(root,'public/404.html')).pipe(res);return}
 res.writeHead(200,{'Content-Type':types[extname(file)]||'application/octet-stream','X-Content-Type-Options':'nosniff','Referrer-Policy':'same-origin','Cache-Control':file.includes(`${sep}fonts${sep}`)?'public,max-age=31536000,immutable':'no-cache','Content-Security-Policy':"default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; font-src 'self'; base-uri 'self'"});createReadStream(file).pipe(res);
});
server.listen(Number(process.env.PORT||8000),'0.0.0.0',()=>console.log(`Omega 3 preview : http://0.0.0.0:${process.env.PORT||8000} · PHP API : 127.0.0.1:${backendPort}`));
function shutdown(){server.close();backend.kill('SIGTERM')};process.on('SIGTERM',shutdown);process.on('SIGINT',shutdown);
