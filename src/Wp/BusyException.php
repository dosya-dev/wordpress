<?php
namespace Dosya\Backup\Wp;

/** Another backup or restore is running, so this one did not start. */
final class BusyException extends \RuntimeException
{
}
