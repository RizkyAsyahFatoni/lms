<?php

namespace App\Services;

/** Akun persona sudah ada tetapi tidak sesuai definisi (nonaktif atau perannya berbeda); tidak diubah otomatis. */
class TesterPersonaInvalid extends TesterIdentityConflict {}
