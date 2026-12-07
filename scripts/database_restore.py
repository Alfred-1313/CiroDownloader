"""Database and cookie restore, called under the host manager/updater operation lock."""
from collections import Counter
from contextlib import closing
from datetime import datetime, timezone
import hashlib
import hmac
from heapq import nlargest
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import sqlite3
import stat
import tempfile
import zipfile

MAX_ZIP = 20 * 1024 * 1024
MAX_DATABASE = 256 * 1024 * 1024
SERVICES = ('bot', 'worker', 'radio', 'adult-handoff')
MAX_COOKIE = 1024 * 1024
MAX_JARS = 10
MAX_MANIFEST = 16384
COOKIE_PATHS = {
    'yt': ('youtube-cookies.txt', 'YOUTUBE_COOKIES_FILE'),
    'ytc': ('youtube-checker-cookies.txt', None),
    'ig': ('instagram-cookies.txt', 'INSTAGRAM_COOKIES_FILE'),
    'igs': ('instagram-stories-cookies.txt', None),
    'igc': ('instagram-checker-cookies.txt', None),
    'pin': ('pinterest-cookies.txt', 'PINTEREST_COOKIES_FILE'),
    'tt': ('tiktok-cookies.txt', 'TIKTOK_COOKIES_FILE'),
    'x': ('twitter-cookies.txt', 'TWITTER_COOKIES_FILE'),
}
COOKIE_ID = re.compile(r'main|pool|[a-f0-9]{12}')
SHA256 = re.compile(r'[a-f0-9]{64}')


def cookie_member(key):
    service, slash, ident = key.partition('/')
    if not slash or service not in COOKIE_PATHS or not COOKIE_ID.fullmatch(ident):
        raise ValueError('Invalid cookie member')
    return 'cookies/' + key + ('.json' if ident == 'pool' else '.txt')



def write_json(path, value):
    temporary = path.with_suffix('.partial')
    try:
        with temporary.open('w') as stream:
            os.chmod(temporary, 0o600)
            json.dump(value, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
        sync_directory(path.parent)
    finally:
        temporary.unlink(missing_ok=True)


class BackupSignatureError(ValueError):
    """The archive is not signed by this installation or any retained token."""


def read_private(path, owner, limit):
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
    try:
        with os.fdopen(os.open(path, flags), 'rb') as stream:
            info = os.fstat(stream.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_uid != owner or info.st_mode & 0o077 or info.st_size > limit:
                return b''
            return stream.read(limit + 1)
    except OSError:
        return b''


def prior_tokens(backups, issuer):
    if backups.is_symlink() or not backups.is_dir():
        return
    info = backups.stat()
    if info.st_uid != os.geteuid() or info.st_mode & 0o077:
        return
    # These are the existing snapshots made by Settings before applying a token.
    paths = nlargest(64, (path for path in backups.iterdir()
                          if re.fullmatch(r'ciro-config-[0-9]{8}-[0-9]{6}-[0-9]{6}\.env', path.name)))
    for path in paths:
        value = read_private(path, os.geteuid(), 16384).decode('utf-8', errors='replace')
        for line in value.splitlines():
            key, _, token = line.partition('=')
            token = token.strip().strip('"').strip("'")
            if key.strip() == 'BOT_TOKEN' and re.fullmatch(r'[0-9]{1,20}:[A-Za-z0-9_-]+', token) and token.split(':', 1)[0] == issuer:
                yield token
                break


def verify_signature(manifest, schema, issuer, cookies, bot_token, signing_key, legacy_tokens):
    digest = manifest.get('sha256')
    signature = manifest.get('signature')
    if not isinstance(digest, str) or not SHA256.fullmatch(digest) or not isinstance(signature, str) or not SHA256.fullmatch(signature):
        raise BackupSignatureError('Invalid backup signature')
    payload = f'ciro-database-backup:{schema}:{issuer}:{digest}'
    if schema >= 2:
        payload += ''.join(f'\n{key}:{cookies[key]}' for key in sorted(cookies))

    def matches(key):
        return hmac.compare_digest(hmac.new(key.encode(), payload.encode(), hashlib.sha256).hexdigest(), signature)

    if schema == 3:
        if signing_key and SHA256.fullmatch(signing_key) and matches(signing_key):
            return
    else:
        if issuer == bot_token.split(':', 1)[0] and matches(bot_token):
            return
        if legacy_tokens and any(matches(token) for token in legacy_tokens(issuer)):
            return
    raise BackupSignatureError('Invalid backup identity or signature')


def unpack(path, folder, bot_token, *, signing_key=None, legacy_tokens=None):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > MAX_ZIP:
        raise ValueError('Invalid backup')
    destination = Path(folder) / 'zero.sqlite'
    with zipfile.ZipFile(path) as archive:
        names = archive.namelist()
        if not 2 <= len(names) <= 2 + len(COOKIE_PATHS) * (MAX_JARS + 1) or not {'manifest.json', 'zero.sqlite'}.issubset(names):
            raise ValueError('Invalid backup members')
        if archive.getinfo('manifest.json').file_size > MAX_MANIFEST or not 100 <= archive.getinfo('zero.sqlite').file_size <= MAX_DATABASE:
            raise ValueError('Invalid backup size')
        manifest = json.loads(archive.read('manifest.json'))
        schema = manifest.get('schema')
        issuer = manifest.get('bot_id')
        if (manifest.get('format') != 'ciro-database-backup' or type(schema) is not int or schema not in (1, 2, 3)
                or not isinstance(issuer, str) or not re.fullmatch(r'[0-9]{1,20}', issuer)):
            raise ValueError('Invalid backup identity')
        cookies = manifest.get('cookies') if schema >= 2 else {}
        if not isinstance(cookies, dict) or len(cookies) != len(names) - 2:
            raise ValueError('Invalid cookie manifest')
        expected = {'manifest.json', 'zero.sqlite'}
        counts = Counter(key.split('/', 1)[0] for key in cookies if not key.endswith('/pool'))
        for key, digest in cookies.items():
            member = cookie_member(key)
            if member not in names or not isinstance(digest, str) or not SHA256.fullmatch(digest):
                raise ValueError('Invalid cookie manifest')
            if not 1 <= archive.getinfo(member).file_size <= MAX_COOKIE or not 1 <= counts[key.split('/', 1)[0]] <= MAX_JARS:
                raise ValueError('Invalid cookie size')
            expected.add(member)
        if len(expected) != len(names) or expected != set(names):
            raise ValueError('Invalid backup members')
        verify_signature(manifest, schema, issuer, cookies, bot_token, signing_key, legacy_tokens)
        for key, digest in cookies.items():
            member = cookie_member(key)
            with archive.open(member) as stream:
                data = stream.read(MAX_COOKIE + 1)
            if len(data) != archive.getinfo(member).file_size or hashlib.sha256(data).hexdigest() != digest:
                raise ValueError('Invalid cookie digest')
            cookie = Path(folder) / member
            cookie.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            with cookie.open('xb') as output:
                os.chmod(cookie, 0o600)
                output.write(data)
        digest = hashlib.sha256()
        size = 0
        with archive.open('zero.sqlite') as source, destination.open('xb') as output:
            os.chmod(destination, 0o600)
            while block := source.read(1024 * 1024):
                size += len(block)
                if size > MAX_DATABASE:
                    raise ValueError('Invalid expanded size')
                digest.update(block)
                output.write(block)
        if digest.hexdigest() != manifest.get('sha256'):
            raise ValueError('Invalid backup digest')
    with destination.open('rb') as stream:
        if stream.read(16) != b'SQLite format 3\0':
            raise ValueError('Invalid database header')
    with closing(sqlite3.connect(destination.as_uri() + '?mode=ro', uri=True)) as db:
        # The signature is checked before opening SQLite. Keep native JSON expression indexes
        # readable on system SQLite versions that do not yet mark json_type() innocuous.
        objects = db.execute('SELECT type,name,sql FROM sqlite_master').fetchall()
        if any(kind not in ('table', 'index') or 'virtual table' in (sql or '').lower() for kind, _, sql in objects):
            raise ValueError('Unsupported database objects')
        required = {'settings': {'key', 'value'}, 'jobs': {'id', 'status', 'user_id', 'chat_id'}, 'users': {'id'}}
        for table, columns in required.items():
            if not columns.issubset({row[1] for row in db.execute('PRAGMA table_info(' + table + ')')}):
                raise ValueError('Invalid application database')
        if db.execute('PRAGMA quick_check(1)').fetchone()[0] != 'ok':
            raise ValueError('Damaged database')
    return destination


def safe_cookie_path(data, relative):
    parts = PurePosixPath(relative).parts
    if not parts or not all(re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9_.-]*', part) for part in parts):
        raise ValueError('Invalid managed cookie path')
    path = data
    for part in parts[:-1]:
        path = path / part
        if path.is_symlink() or (path.exists() and not path.is_dir()):
            raise ValueError('Invalid cookie directory')
    path = path / parts[-1]
    if path.is_symlink() or (path.exists() and not path.is_file()):
        raise ValueError('Invalid managed cookie file')
    return path


def cookie_changes(data, env, source):
    """Map signed service IDs to this installation's cookie files."""
    if not (source / 'cookies').is_dir():
        return {}
    changes = {}
    managed = set()
    for service, (default, variable) in COOKIE_PATHS.items():
        incoming = source / 'cookies' / service
        configured = env.get(variable, '') if variable else ''
        if configured:
            # The updater can map the Compose data volume, but cannot write into arbitrary host paths.
            container = PurePosixPath('/app') / configured
            try:
                relative = container.relative_to('/app/storage').as_posix()
            except ValueError as error:
                if incoming.is_dir():
                    raise ValueError('Cookie path is outside the managed data volume') from error
                continue
        else:
            relative = default
        if relative in managed:
            raise ValueError('Overlapping cookie pools')
        managed.add(relative)
        if not incoming.is_dir():
            continue
        if not relative.endswith('.txt') or relative.startswith('database-backups/'):
            raise ValueError('Invalid configured cookie path')
        primary = safe_cookie_path(data, relative)
        directory = Path(str(primary) + '.d')
        if directory.is_symlink() or (directory.exists() and not directory.is_dir()):
            raise ValueError('Invalid cookie pool directory')
        added = {relative: incoming / 'main.txt', relative + '.pool': incoming / 'pool.json'}
        extra_jars = {item.name for item in directory.glob('*.txt') if re.fullmatch(r'[a-f0-9]{12}\.txt', item.name)}
        extra_jars.update(item.name for item in incoming.glob('*.txt') if item.name != 'main.txt')
        for name in extra_jars:
            added[relative + '.d/' + name] = incoming / name
        if changes.keys() & added.keys():
            raise ValueError('Overlapping cookie pools')
        for name, item in added.items():
            safe_cookie_path(data, name)
            changes[name] = item if item.is_file() else None
    return changes


def sync_directory(path):
    descriptor = os.open(path, os.O_DIRECTORY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def sanitize(path, current, job):
    """Retain durable settings/subscriptions, invalidate work and Telegram controls from the past."""
    with closing(sqlite3.connect(path)) as db:
        tables = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        offset = db.execute("SELECT value FROM settings WHERE key='offset'").fetchone()
        # Telegram can choose a new update-ID sequence after a long idle period.
        # Preserve the live cursor exactly; an old backup must neither rewind nor jump it forward.
        current['offset'] = str(int(current.get('offset', offset[0] if offset else 0)))
        for table in ('membership_cache', 'membership_panels', 'membership_downloads', 'states', 'jobs', 'help_messages', 'music_menus', 'timed_deletes', 'shares',
                      'ig_check_panels', 'yt_check_panels', 'checker_menus', 'radio_panels', 'radio_sessions',
                      'radio_queue', 'radio_picks', 'update_requests', 'database_restore_files'):
            if table in tables:
                db.execute('DELETE FROM ' + table)
        for prefix in ('ig_check_', 'yt_check_'):
            if prefix + 'subs' not in tables:
                continue
            columns = {row[1] for row in db.execute('PRAGMA table_info(' + prefix + 'subs)')}
            fields = [field + '=0' for field in ('posts_ready', 'stories_ready', 'extra_ready') if field in columns]
            db.execute('UPDATE ' + prefix + 'subs SET ' + ','.join(fields + ['generation=generation+1']))
            db.execute("UPDATE " + prefix + "targets SET lease='',lease_until=0,next_check=0")
            db.execute("UPDATE " + prefix + "deliveries SET status=CASE WHEN status='sending' THEN 'uncertain' ELSE 'cancelled' END WHERE status IN ('pending','queued','retry','sending','offered')")
        if 'radio_stations' in tables:
            db.execute("UPDATE radio_stations SET live=0,live_since=0,command='',now=''")
        db.execute("DELETE FROM settings WHERE key GLOB 'database.menu.*' OR key GLOB 'database.backup.now.*' OR key GLOB 'cookie.parts.*' OR key GLOB 'cookie.partial.*' OR key GLOB 'update_menu*' OR key GLOB 'update_rollback_confirm*' OR key IN ('poller_heartbeat','worker_heartbeat','updater_heartbeat','update_in_progress','poller.bot_id')")
        current.update({'poller_heartbeat': '0', 'worker_heartbeat': '0', 'update_in_progress': '1', 'database.restore.active': '1'})
        db.executemany('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', current.items())
        db.execute('''CREATE TABLE IF NOT EXISTS update_requests(id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,chat_id INTEGER NOT NULL,message_id INTEGER NOT NULL DEFAULT 0,
            action TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'queued',created INTEGER NOT NULL,thread_id INTEGER NOT NULL DEFAULT 0)''')
        if 'thread_id' not in {row[1] for row in db.execute('PRAGMA table_info(update_requests)')}:
            db.execute('ALTER TABLE update_requests ADD COLUMN thread_id INTEGER NOT NULL DEFAULT 0')
        db.execute("INSERT INTO update_requests(id,user_id,chat_id,message_id,action,status,created,thread_id) VALUES(?,?,?,?,'database_restore','running',?,0)",
                   (job['id'], job['user_id'], job['chat_id'], job['message_id'], job['created']))
        db.commit()
        db.execute('PRAGMA wal_checkpoint(TRUNCATE)')
        db.execute('PRAGMA journal_mode=DELETE')


class Restore:
    def __init__(self, agent, state, backups):
        self.agent = agent
        self.state, self.backups = Path(state), Path(backups)
        self.journal = self.state / 'database-restore.json'

    def notify(self, key):
        # Never let an old database record rebind the original requested private result message.
        try:
            self.agent.api('editMessageText', {'chat_id': self.agent.job['chat_id'], 'message_id': self.agent.job['message_id'],
                           'text': self.agent.ui(key), 'parse_mode': 'HTML', 'reply_markup': {'inline_keyboard': []}})
        except Exception:
            pass

    def stop(self):
        self.agent.run('docker', 'compose', 'stop', *SERVICES, timeout=90)

    def start(self, services):
        if not services or any(service not in SERVICES for service in services):
            raise ValueError('Invalid restore services')
        self.agent.run('docker', 'compose', 'up', '-d', '--no-deps', '--no-build', *services, timeout=180)
        self.agent.verify()

    def replace(self, source):
        destination = self.agent.data / 'zero.sqlite'
        temporary = self.agent.data / '.database-restore.sqlite'
        if destination.is_symlink() or temporary.is_symlink():
            raise ValueError('Invalid database path')
        try:
            with source.open('rb') as src, temporary.open('wb') as dst:
                shutil.copyfileobj(src, dst, 1024 * 1024)
                dst.flush()
                os.fsync(dst.fileno())
            os.chmod(temporary, 0o600)
            os.chown(temporary, self.agent.uid, -1)
            # All container writers are stopped and all host connections closed at this point.
            for suffix in ('-wal', '-shm'):
                destination.with_name(destination.name + suffix).unlink(missing_ok=True)
            os.replace(temporary, destination)
            sync_directory(destination.parent)
        finally:
            temporary.unlink(missing_ok=True)

    def replace_cookies(self, changes):
        staging = self.agent.data / 'database-backups'
        if staging.is_symlink():
            raise ValueError('Invalid cookie staging directory')
        for name, source in changes.items():
            path = safe_cookie_path(self.agent.data, name)
            if source is None:
                if path.exists():
                    path.unlink()
                    sync_directory(path.parent)
                continue
            if source.is_symlink() or not source.is_file():
                raise ValueError('Missing cookie snapshot')
            parent = self.agent.data
            for part in Path(name).parts[:-1]:
                child = parent / part
                if not child.exists():
                    child.mkdir(mode=0o700)
                    os.chown(child, self.agent.uid, -1)
                    sync_directory(parent)
                parent = child
            fd, filename = tempfile.mkstemp(prefix='cookie-restore-', dir=staging)
            temporary = Path(filename)
            try:
                with os.fdopen(fd, 'wb') as output, source.open('rb') as input_file:
                    shutil.copyfileobj(input_file, output, MAX_COOKIE)
                    output.flush()
                    os.fsync(output.fileno())
                os.chown(temporary, self.agent.uid, -1)
                os.replace(temporary, path)
                sync_directory(path.parent)
            finally:
                temporary.unlink(missing_ok=True)

    def save_cookies(self, backup, changes):
        if not changes:
            return []
        folder = backup.with_suffix('.cookies')
        folder.mkdir(mode=0o700)
        records = []
        try:
            for index, name in enumerate(changes):
                current = safe_cookie_path(self.agent.data, name)
                exists = current.is_file()
                if exists:
                    with current.open('rb') as src, (folder / str(index)).open('xb') as dst:
                        os.chmod(folder / str(index), 0o600)
                        shutil.copyfileobj(src, dst, MAX_COOKIE)
                        dst.flush()
                        os.fsync(dst.fileno())
                records.append([name, exists])
            sync_directory(folder)
            sync_directory(self.backups)
        except BaseException:
            shutil.rmtree(folder)
            raise
        return records

    def recover_cookies(self, backup, record):
        folder = backup.with_suffix('.cookies')
        records = record.get('cookie_files', [])
        if records and (folder.is_symlink() or not folder.is_dir()):
            raise ValueError('Missing recovery cookies')
        self.replace_cookies({name: folder / str(index) if exists else None
                              for index, (name, exists) in enumerate(records)})

    def finish(self, key, failed=False):
        with self.agent.db() as db:
            db.execute("UPDATE update_requests SET status=? WHERE id=? AND action='database_restore'", ('failed' if failed else 'done', self.agent.job['id']))
            db.execute("INSERT INTO settings(key,value) VALUES('update_in_progress','0') ON CONFLICT(key) DO UPDATE SET value='0'")
            db.execute("INSERT INTO settings(key,value) VALUES('database.restore.active','0') ON CONFLICT(key) DO UPDATE SET value='0'")
            db.execute("INSERT INTO settings(key,value) VALUES('updater_heartbeat',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", (str(int(datetime.now(timezone.utc).timestamp())),))
            if db.execute("SELECT 1 FROM sqlite_master WHERE name='database_restore_files' AND type='table'").fetchone():
                db.execute('DELETE FROM database_restore_files WHERE request_id=?', (self.agent.job['id'],))
        self.notify(key)

    def recover(self):
        if not self.journal.exists():
            return False
        record = json.loads(self.journal.read_text())
        self.agent.job = record['job']
        name = record['backup']
        if not re.fullmatch(r'database-before-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\.sqlite', name):
            raise ValueError('Invalid recovery path')
        backup = self.backups / name
        if backup.is_symlink() or not backup.is_file():
            raise ValueError('Missing recovery database')
        if record.get('phase') == 'committed':
            self.finish('database_restore_done')
        else:
            self.stop()
            self.replace(backup)
            self.recover_cookies(backup, record)
            self.agent.set('poller_heartbeat', 0)
            self.agent.set('worker_heartbeat', 0)
            self.agent.set('update_in_progress', 1)
            self.agent.set('database.restore.active', 1)
            self.start(record['services'])
            self.finish('database_restore_recovered', failed=True)
        self.journal.unlink()
        self.cleanup_input(record.get('token', ''))
        return True

    def cleanup_input(self, token):
        folder = self.agent.data / 'database-backups'
        if folder.is_dir() and not folder.is_symlink():
            for partial in folder.glob('cookie-restore-*'):
                if re.fullmatch(r'cookie-restore-[a-z0-9_]{8}', partial.name):
                    partial.unlink(missing_ok=True)
        if re.fullmatch('[a-f0-9]{32}', token):
            path = self.agent.data / 'database-backups' / ('import-' + token + '.zip')
            if not path.parent.is_symlink():
                path.unlink(missing_ok=True)

    def run(self):
        token = ''
        stopped = False
        services = None
        try:
            job = self.agent.job
            with self.agent.db() as db:
                if not self.agent.authorized(job, db) or job['chat_id'] != job['user_id']:
                    raise ValueError('Unauthorized restore')
                row = db.execute('SELECT token,sha256 FROM database_restore_files WHERE request_id=?', (job['id'],)).fetchone()
                if not row or not re.fullmatch('[a-f0-9]{32}', row['token']):
                    raise ValueError('Invalid restore request')
                token, expected = row['token'], row['sha256']
            folder = self.agent.data / 'database-backups'
            archive = folder / ('import-' + token + '.zip')
            if folder.is_symlink() or archive.is_symlink() or archive.stat().st_size > MAX_ZIP:
                raise ValueError('Invalid restore archive')
            if hashlib.sha256(archive.read_bytes()).hexdigest() != expected:
                raise ValueError('Changed restore archive')
            self.backups.mkdir(mode=0o700, parents=True, exist_ok=True)
            with tempfile.TemporaryDirectory(prefix='.database-import-', dir=self.backups) as temporary:
                signing_key = read_private(self.agent.data / '.database-backup-signing-key', self.agent.uid, 64)
                source = unpack(archive, temporary, self.agent.env['BOT_TOKEN'], signing_key=signing_key.decode('ascii', errors='replace'),
                                legacy_tokens=lambda issuer: prior_tokens(self.backups, issuer))
                cookie_changes(self.agent.data, self.agent.env, source.parent)
                self.notify('database_restore_working')
                self.agent.set('update_in_progress', 1)
                services = self.agent.database_services()
                stopped = True
                self.stop()
                cookies = cookie_changes(self.agent.data, self.agent.env, source.parent)
                backup = self.backups / ('database-before-' + datetime.now(timezone.utc).strftime('%Y%m%d-%H%M%S') + '-' + token + '.sqlite')
                # agent.db() temporarily uses the container UID, which cannot traverse the
                # root-only backups directory. Snapshot in the private volume first, then
                # copy into the host recovery directory after privileges are restored.
                snapshot = folder / ('recovery-' + token + '.sqlite')
                if snapshot.is_symlink():
                    raise ValueError('Invalid recovery snapshot')
                snapshot.unlink(missing_ok=True)  # A pre-journal interruption left only a disposable snapshot.
                created_backup = False
                try:
                    with self.agent.db() as db:
                        with closing(sqlite3.connect(snapshot)) as destination:
                            db.backup(destination)
                        current = dict(db.execute("SELECT key,value FROM settings WHERE key IN ('offset','bot_id','bot_username','poller.bot_id','update_installed_revision','update_new_changes','update_previous_version','last_update_at','database.backup.enabled','database.backup.chat','database.backup.minutes','database.backup.next','adult.handoff.enabled','adult.handoff.username')"))
                    with snapshot.open('rb') as src, backup.open('xb') as dst:
                        created_backup = True
                        os.chmod(backup, 0o600)
                        shutil.copyfileobj(src, dst, 1024 * 1024)
                        dst.flush()
                        os.fsync(dst.fileno())
                except BaseException:
                    if created_backup:
                        backup.unlink(missing_ok=True)
                    raise
                finally:
                    snapshot.unlink(missing_ok=True)
                # The companion secret stays on this installation, outside the ZIP.
                # Keep only its live settings, never an archived username or switch.
                companion_dir = self.agent.data / 'adult-handoff'
                companion = b'' if companion_dir.is_symlink() else read_private(companion_dir / 'token', self.agent.uid, 512).strip()
                main_id = self.agent.env['BOT_TOKEN'].split(':', 1)[0].encode('ascii')
                username = current.get('adult.handoff.username', '')
                usable = (re.fullmatch(rb'[0-9]+:[A-Za-z0-9_-]+', companion)
                          and companion.split(b':', 1)[0] != main_id
                          and re.fullmatch(r'[A-Za-z0-9_]{5,32}', username))
                current['adult.handoff.username'] = username if usable else ''
                current['adult.handoff.enabled'] = '1' if usable and current.get('adult.handoff.enabled') == '1' else '0'
                record = {'job': job, 'backup': backup.name, 'services': services, 'token': token, 'phase': 'prepared'}
                record['cookie_files'] = self.save_cookies(backup, cookies)
                write_json(self.journal, record)
                sanitize(source, current, job)
                self.replace(source)
                self.replace_cookies(cookies)
                self.start(services)
                record['phase'] = 'committed'
                write_json(self.journal, record)
                self.finish('database_restore_done')
                self.journal.unlink()
                # Keep the previous database for recovery, not an unbounded series of automatic copies.
                try:
                    for old in self.backups.glob('database-before-*.sqlite'):
                        if old != backup and re.fullmatch(r'database-before-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\.sqlite', old.name) and not old.is_symlink():
                            cookie_backup = old.with_suffix('.cookies')
                            if cookie_backup.is_dir() and not cookie_backup.is_symlink():
                                shutil.rmtree(cookie_backup)
                            old.unlink()
                except OSError:
                    pass  # Optional retention cannot turn a verified restore into a failed result.
        except Exception as error:
            if self.journal.exists():
                try:
                    self.recover()
                except Exception:
                    self.notify('database_restore_recovery_pending')
                    return
            else:
                # No replacement can have happened before the durable recovery record.
                if stopped:
                    try:
                        self.start(services)
                    except Exception:
                        pass
                self.finish('database_restore_signature' if isinstance(error, BackupSignatureError)
                            else 'database_restore_failed', failed=True)
        finally:
            if not self.journal.exists():
                self.cleanup_input(token)
