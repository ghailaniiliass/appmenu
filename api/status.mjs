// Diagnostic réseau minimal (Node). Sert à vérifier, sur un déploiement donné,
// que la plateforme injecte bien la configuration et que la base est joignable
// depuis la région des fonctions. Ne divulgue aucune valeur secrète.
export default async function handler(req, res) {
  const started = Date.now();
  const report = {
    runtime: `node ${process.version}`,
    region: process.env.VERCEL_REGION || null,
    deployment: process.env.VERCEL_URL || null,
    url: req.url,
    env: {
      DATABASE_URL: Boolean(process.env.DATABASE_URL),
      DB_SCHEMA: process.env.DB_SCHEMA || null,
      APP_ENV: process.env.APP_ENV || null,
      SESSION_DRIVER: process.env.SESSION_DRIVER || null,
      ADMIN_EMAIL: Boolean(process.env.ADMIN_EMAIL),
      ADMIN_PASSWORD: Boolean(process.env.ADMIN_PASSWORD),
    },
    php: null,
    database: null,
  };

  let host = null;
  let user = null;
  let database = null;
  let sslmode = null;
  try {
    const target = new URL(process.env.DATABASE_URL || '');
    host = target.hostname;
    database = target.pathname.replace(/^\//, '');
    user = decodeURIComponent(target.username);
    sslmode = target.searchParams.get('sslmode');
    report.target = { host, database, user: user.split('.')[0] + '.<ref>', sslmode };
  } catch (error) {
    report.target = { error: 'DATABASE_URL invalide ou absente' };
  }

  if (host) {
    const net = await import('node:net');
    report.database = await new Promise((resolve) => {
      const socket = net.connect({ host, port: 5432 });
      const done = (result) => {
        socket.destroy();
        resolve({ ...result, ms: Date.now() - started });
      };
      socket.setTimeout(8000);
      socket.once('connect', () => done({ tcp: 'open' }));
      socket.once('timeout', () => done({ tcp: 'timeout' }));
      socket.once('error', (error) => done({ tcp: 'error', code: error.code, message: error.message }));
    });
  }

  res.setHeader('Cache-Control', 'no-store');
  res.status(200).json(report);
}
