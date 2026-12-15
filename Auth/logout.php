<?php
declare(strict_types=1);

if (!is_post()) {
    redirect('dashboard');
}
csrf_verify();
logout_user();
