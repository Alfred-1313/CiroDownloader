#!/usr/bin/env python3
"""Reclaim Ciro's disposable files with its bot/worker/radio stopped. Never remove volumes."""
import argparse
import os
from pathlib import Path
import re
import shutil
import stat
import tarfile
import time

from maintenance import Maintenance, MaintenanceError, operation_lock
import updater


TELEGRAM_MEDIA_DIRS = ('temp', 'documents', 'videos', 'photos', 'audio', 'voice', 'video_notes', 'animations', 'thumbnails')


def telegram_api_media_paths(telegram_api, max_age_seconds=0):
    telegram_api = Path(telegram_api)
    if telegram_api.is_symlink() or not telegram_api.is_dir():
        return []
    cutoff = time.time() - max_age_seconds if max_age_seconds > 0 else None
    paths = []
    for bot_dir in telegram_api.iterdir():
        if bot_dir.is_symlink() or not bot_dir.is_dir() or not re.fullmatch(r'\d+:[A-Za-z0-9_-]+', bot_dir.name):
            continue
        for sub in TELEGRAM_MEDIA_DIRS:
            folder = bot_dir / sub
            if folder.is_symlink() or not folder.is_dir():
                continue
            for entry in folder.iterdir():
                if cutoff is not None:
                    try:
                        if entry.lstat().st_mtime > cutoff:
                            continue
                    except OSError:
                        continue
                paths.append(entry)
    return paths


def clean_files(data, logs, apply=False, telegram_api=None, telegram_api_max_age=0):
    data, logs = Path(data), Path(logs)
    if data.is_symlink() or not data.is_dir():
        raise MaintenanceError('Unsafe application data path.')
    paths = []
    downloads = data / 'downloads'
    if downloads.is_symlink():
        raise MaintenanceError('Unsafe downloads path.')
    if downloads.is_dir():
        paths.extend(p for p in downloads.iterdir() if re.fullmatch(r'(?:job-\d+-[a-f0-9]+|checker-[a-f0-9]{12}|menu-[a-f0-9]{8,})', p.name))
    paths.extend(p for p in data.iterdir() if re.fullmatch(r'(?:speedtest|diagnostic)-[a-f0-9]{8,}', p.name))
    cache = data / 'yt-cache'
    if cache.exists() or cache.is_symlink():
        paths.append(cache)
    if logs.is_dir() and not logs.is_symlink():
        paths.extend(p for p in logs.iterdir() if re.fullmatch(r'step-[A-Za-z0-9_-]+\.log', p.name))
    if telegram_api is not None:
        paths.extend(telegram_api_media_paths(telegram_api, max_age_seconds=telegram_api_max_age))
    count = 0
    for path in paths:
        mode = path.lstat().st_mode
        if not (stat.S_ISREG(mode) or stat.S_ISDIR(mode) or stat.S_ISLNK(mode)):
            continue
        count += 1
        if apply:
            if stat.S_ISDIR(mode):
                shutil.rmtree(path)  # Python does not follow symlinks within the tree.
            else:
                path.unlink()
    return count


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='delete disposable files and obsolete automatic update artifacts')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise MaintenanceError('Run cleanup as root.')
    app = Maintenance()
    with operation_lock():
        app.check_project()
        if app.running():
            raise MaintenanceError('Stop bot, worker and radio first: CiroDownloader stop')
        data = Path(app.command('docker', 'volume', 'inspect', 'ciro-downloader_data', '--format', '{{.Mountpoint}}'))
        tg_api = None
        tg_max_age = 0
        try:
            mount = app.command('docker', 'volume', 'inspect', 'ciro-downloader-telegram-api-data', '--format', '{{.Mountpoint}}')
            if mount:
                tg_api = Path(mount)
                running = app.command('docker', 'ps', '--filter', 'name=ciro-downloader-telegram-api', '--format', '{{.Names}}')
                if running.strip():
                    tg_max_age = 3600
        except MaintenanceError:
            tg_api = None
        count = clean_files(data, Path('/var/log/ciro-downloader'), args.apply, telegram_api=tg_api, telegram_api_max_age=tg_max_age)
        if args.apply:
            updater.prune_previous()
            try:
                updater.prune_docker_cache()
            except Exception:
                pass
        print(('Removed ' if args.apply else 'Would remove ') + str(count) + ' disposable entries.')
        print('Database, cookies, radio, unsent galleries, paused batches and Telegram API sessions are preserved.')


if __name__ == '__main__':
    try:
        main()
    except (MaintenanceError, RuntimeError, OSError, ValueError, KeyError, tarfile.TarError):
        print('Cleanup stopped. Check service status and the retained rollback record; no volume should be removed.')
        raise SystemExit(1)
