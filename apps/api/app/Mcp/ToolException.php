<?php

namespace App\Mcp;

use RuntimeException;

/** A refusal whose message is safe to show the assistant verbatim. */
class ToolException extends RuntimeException {}
