<?php

namespace App\Ai;

use RuntimeException;

/** Kuota pesan chat pengguna sudah habis; berbeda dari batas biaya. */
class KuotaHabis extends RuntimeException {}
