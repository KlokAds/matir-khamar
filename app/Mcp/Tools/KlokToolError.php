<?php

namespace App\Mcp\Tools;

use RuntimeException;

/** A refusal Klok reads as the tool's answer (why, and what to do instead). */
class KlokToolError extends RuntimeException {}
