// The official image runs this only on a new, empty MongoDB volume.
const username = process.env.MONGO_QUERY_USERNAME || 'mifolyo_query';
const password = process.env.MONGO_QUERY_PASSWORD;
if (!password || username === process.env.MONGO_INITDB_ROOT_USERNAME) {
    throw new Error('Fresh MongoDB initialization requires a separate query user/password.');
}
db.getSiblingDB('moogle').createUser({
    user: username,
    pwd: password,
    roles: [{ role: 'read', db: 'moogle' }],
});
