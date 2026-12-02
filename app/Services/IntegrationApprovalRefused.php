<?php

namespace App\Services;

use RuntimeException;

/** An approval that the two-person rule refuses (EA-9). The message is written to be shown to the approver. */
class IntegrationApprovalRefused extends RuntimeException {}
