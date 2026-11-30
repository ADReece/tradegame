<?php

namespace App\Game;

/** A rule the player broke ("not enough energy"). Rendered as HTTP 422 with the message. */
class GameException extends \RuntimeException {}
