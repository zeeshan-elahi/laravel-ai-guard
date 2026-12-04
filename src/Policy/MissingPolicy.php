<?php

namespace ZeeshanElahi\AiGuard\Policy;

/**
 * Stands in for a tool that no policy names, when such tools are blocked. A second guard
 * middleware that does name the tool replaces it.
 */
class MissingPolicy extends ToolPolicy {}
