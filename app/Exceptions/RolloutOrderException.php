<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Se intentó encender un flag saltándose el orden de los ambientes
 * (ver App\Services\RolloutOrder). Hereda de RuntimeException para que quien
 * ya muestra los errores de FlagChanger lo muestre igual; el comando de los
 * programados lo distingue para no reintentarlo.
 */
class RolloutOrderException extends RuntimeException {}
