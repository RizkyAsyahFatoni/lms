<?php

namespace App\Services;

use RuntimeException;

/** Email akun uji sudah dimiliki akun biasa; akun tersebut tidak boleh diubah. */
class TesterIdentityConflict extends RuntimeException {}
