<?php
namespace Dosya\Backup\Wp\Admin;

/** An uploaded backup is fine itself, but an earlier backup it builds on has to come first. The upload is kept until then. */
final class MissingBaseException extends \RuntimeException
{
}
