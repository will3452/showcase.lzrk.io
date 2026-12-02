<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TicketQueueConflict extends ConflictHttpException {}
