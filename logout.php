<?php
/**
 * Keluar. POST-only + CSRF (GET hanya mengarahkan, tidak pernah mengakhiri sesi).
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

if (!is_post()) {
    redirect(is_logged_in() ? url('dashboard') : 'login.php');
}

csrf_guard();
logout_user();
flash('success', 'Anda sudah keluar.');
redirect('login.php');
