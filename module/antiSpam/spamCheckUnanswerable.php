<?php

namespace Kokonotsuba\Modules\antiSpam;

/** A regex rule could not give an answer on the posted text (the engine hit a limit). */
final class spamCheckUnanswerable extends \RuntimeException {
}
