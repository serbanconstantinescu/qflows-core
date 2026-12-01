// creates the qflows MongoDB users; passwords come from the environment (NFN_ADMIN_PW, NFN_APP_PW, NFN_HARAKA_PW), the database from NFN_DB (MONGO_DB of app.env)
// used by scripts/setup_mongo.sh users, and by the Docker mongo container at its first start (compose.yaml)
// CLD: 2026-12-01T12:00:00Z: NFN_ROLES_ONLY=1: only the role nfnHaraka set to the privileges below (the users and their passwords kept), signed in with NFN_ADMIN_URI
// (mongosh --nodb: the URI is not on the command line); deploy.sh runs it, so an update that changes what Haraka reads needs no new passwords
const DB = process.env.NFN_DB || 'qflows-db';

// Haraka (haraka/plugins/nfn.js): looks up the address (the workflows' live_trigger), stores the message (GridFS filestore) and queues a job
const r = (coll, actions) => ({ resource: { db: DB, collection: coll }, actions });
const HARAKA_PRIVILEGES = [
    r('workflows', [ 'find' ]),
    r('accounts', [ 'find' ]),
    r('inbound_mail_settings', [ 'find' ]),
    r('filestore.files', [ 'find', 'insert', 'update', 'listIndexes', 'createIndex' ]),
    r('filestore.chunks', [ 'find', 'insert', 'listIndexes', 'createIndex' ]),
    r('jobs', [ 'insert' ]),
];

if (process.env.NFN_ROLES_ONLY) {
    const roles = new Mongo(process.env.NFN_ADMIN_URI).getDB(DB);
    if (roles.getRole('nfnHaraka')) {
        roles.updateRole('nfnHaraka', { privileges: HARAKA_PRIVILEGES, roles: [] });
        print('nfnHaraka: ' + HARAKA_PRIVILEGES.map(p => p.resource.collection).join(', '));
    } else {
        print('no role nfnHaraka (no Haraka user here): nothing to change');
    }
    quit(0);
}

const app = db.getSiblingDB(DB);
const admin = db.getSiblingDB('admin');

// run again (authorization still off): qflows's users and role are dropped first, then created with the new passwords; other users are left alone
if (admin.getUser('nfn_admin')) admin.dropUser('nfn_admin');
if (app.getUser('nfn_app')) app.dropUser('nfn_app');
if (app.getUser('nfn_haraka')) app.dropUser('nfn_haraka');
if (app.getRole('nfnHaraka')) app.dropRole('nfnHaraka');

// operators: everything
admin.createUser({ user: 'nfn_admin', pwd: process.env.NFN_ADMIN_PW, roles: [ { role: 'root', db: 'admin' } ] });

// the PHP app (web, daemon, console, ./v sys::indexes): its own database only
app.createUser({ user: 'nfn_app', pwd: process.env.NFN_APP_PW, roles: [ { role: 'readWrite', db: DB } ] });

app.createRole({ role: 'nfnHaraka', privileges: HARAKA_PRIVILEGES, roles: [] });
app.createUser({ user: 'nfn_haraka', pwd: process.env.NFN_HARAKA_PW, roles: [ { role: 'nfnHaraka', db: DB } ] });

print('users: ' + admin.getUsers().users.map(u => u.user).concat(app.getUsers().users.map(u => u.user)).join(', '));
