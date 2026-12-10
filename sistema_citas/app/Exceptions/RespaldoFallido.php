<?php

namespace App\Exceptions;

use RuntimeException;

// HU19: el respaldo o su verificación no se completó; el mensaje es el que ve el responsable de TI
class RespaldoFallido extends RuntimeException {}
