<?php

namespace App\Agent;

use RuntimeException;

/** A confirmed slip the app refused to book; its message says why, in the person's language. */
class DraftFailed extends RuntimeException {}
