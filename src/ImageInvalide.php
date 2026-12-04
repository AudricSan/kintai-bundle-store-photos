<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use RuntimeException;

/** Image refusée : le message est déjà traduit, destiné à l'utilisateur. */
final class ImageInvalide extends RuntimeException {}
