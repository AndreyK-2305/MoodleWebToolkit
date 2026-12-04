<?php

namespace App\Domain\Remote;

use App\Domain\Artifacts\SensitiveValueRedactor;
use App\Enums\ExecutionStatus;
use App\Exceptions\ToolOperationBlocked;
use App\Models\AuditLog;
use App\Models\Execution;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/** An operational choice separate from the immutable academic configuration. */
class RemoteBackupVerification
{
    public function available(Execution $execution): bool
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)
            || ! in_array($execution->status, [ExecutionStatus::RUNNING, ExecutionStatus::WAITING_USER_ACTION], true)) {
            return false;
        }
        $settings = app(RemoteConsolidationUpgrade::class)->settings($execution, $execution->toolBinding->configuration_snapshot ?? []);
        $run = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->latest('id')->first();
        $stage = $run?->evidence['consolidator']['state']['stage'] ?? null;

        return ($settings['distribution_key'] ?? null) === RemoteConsolidationUpgrade::BASIC_BACKUP_TARGET
            || (($settings['distribution_key'] ?? null) === RemoteConsolidationUpgrade::PACKAGING_TARGET
                && $stage === '16-paquete-sitio');
    }

    public function choose(Execution $execution, User $actor, string $mode): void
    {
        $execution->refresh();
        if (! in_array($mode, ['basic', 'exhaustive'], true) || ! $this->available($execution)) {
            throw new ToolOperationBlocked('Esta ejecución no admite cambiar la comprobación de la copia en su etapa actual.');
        }
        $settings = app(RemoteConsolidationUpgrade::class)->settings($execution, $execution->toolBinding->configuration_snapshot ?? []);
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->sole();
        $profile = $settings['destination_profile'];
        if (! is_string($profile) || preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/D', $profile) !== 1) {
            throw new ToolOperationBlocked('Perfil de destino inválido.');
        }
        $run = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->latest('id')->first();
        $choice = ['mode' => $mode, 'actor_id' => $actor->id, 'requested_at_utc' => now()->utc()->toIso8601String(),
            'operation_uuid' => $run?->operation_uuid];
        // Recorded before the stop so a reconciler can recognize this authorized pause.
        $summary = $execution->completion_summary ?? [];
        $execution->forceFill(['completion_summary' => [...$summary, 'backup_verification' => $choice]])->save();
        $code = <<<'PY'
from pathlib import Path
import hashlib,json,os,re,subprocess,tempfile,time
root=Path('/srv/mwt-destinations') / __PROFILE__
choice=json.loads(__CHOICE__)
config=root/'config.yaml'; policy=root/'config/site-backup-verification.json'
if root.is_symlink() or policy.parent.is_symlink() or policy.is_symlink() or config.is_symlink():raise RuntimeError('unsafe_runtime')
choice['config_sha256']=hashlib.sha256(config.read_bytes()).hexdigest()
with tempfile.NamedTemporaryFile(dir=policy.parent,delete=False) as f:
 temp=Path(f.name);f.write(json.dumps(choice).encode());f.flush();os.fsync(f.fileno())
os.chmod(temp,0o600);os.chown(temp,config.stat().st_uid,config.stat().st_gid);os.replace(temp,policy)
paused=False
statepath=root/'reports/assistant-state.json'
state=json.loads(statepath.read_text(encoding='utf-8-sig'))
if __OLD_ENGINE__ and choice['mode']=='basic' and state.get('stage')=='16-paquete-sitio' and state.get('status') in ['running','completed']:
 package=root/'exports/phase8/paquete-sitio-consolidado.zip'
 summary=json.loads((root/'exports/phase8/site_package_summary.json').read_text(encoding='utf-8-sig'))
 if summary.get('status')!='sealed' or summary.get('maintenance_mode_restored') is not True or package.stat().st_size!=summary.get('package_bytes') or summary.get('config_sha256')!=choice['config_sha256']:
  raise RuntimeError('sealed_package_required_before_pause')
 candidates=[]
 for p in Path('/proc').iterdir():
  if not p.name.isdigit():continue
  try:
   if (p/'comm').read_text().strip()!='pwsh':continue
   for fd in (p/'fd').iterdir():
    if os.path.samestat(fd.stat(),package.stat()):
     info=dict(line.split(':',1) for line in (p/'fdinfo'/fd.name).read_text().splitlines())
     if int(info['flags'].strip(),8) & 3:raise RuntimeError('archive_writer_still_active')
     candidates.append(p);break
  except OSError:continue
 if len(candidates)!=1:raise RuntimeError('unique_readonly_verifier_required')
 p=candidates[0]
 # The package is already sealed and its SHA exists; stop only its redundant reader.
 # SSM's confinement may forbid signalling a Docker process from the host.
 # Address the already identified process inside its own verified container.
 match=re.search(r'docker[-/]([a-f0-9]{64})', (p/'cgroup').read_text())
 if not match:raise RuntimeError('verifier_container_not_identified')
 container=match.group(1)
 service=subprocess.check_output(['docker','inspect','--format','{{index .Config.Labels "com.docker.compose.service"}}',container],text=True).strip()
 if service!='assistant-runtime':raise RuntimeError('unexpected_verifier_container')
 status=dict(line.split(':',1) for line in (p/'status').read_text().splitlines() if ':' in line)
 innerpid=int(status['NSpid'].split()[-1])
 uid=int(status['Uid'].split()[0])
 subprocess.run(['docker','exec','--user',str(uid),container,'bash','-c','kill -TERM "$1"','verifier-stop',str(innerpid)],check=True,capture_output=True)
 for _ in range(50):
  if not p.exists():break
  time.sleep(.1)
 if p.exists():raise RuntimeError('verifier_did_not_stop')
 state.update(status='waiting_manual',message='Comprobación exhaustiva omitida por el administrador. Copia sellada conservada; actualizar el motor y continuar con comprobación básica.')
 with tempfile.NamedTemporaryFile(dir=statepath.parent,delete=False) as f:
  temp=Path(f.name);f.write(json.dumps(state).encode());f.flush();os.fsync(f.fileno())
 os.chmod(temp,0o600);os.chown(temp,config.stat().st_uid,config.stat().st_gid);os.replace(temp,statepath)
 paused=True
print(json.dumps({'mode':choice['mode'],'paused_redundant_verifier':paused,'config_sha256':choice['config_sha256']}))
PY;
        $code = str_replace(['__PROFILE__', '__CHOICE__', '__OLD_ENGINE__'], [json_encode($profile, JSON_THROW_ON_ERROR),
            json_encode(json_encode($choice, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR),
            ($settings['distribution_key'] ?? null) === RemoteConsolidationUpgrade::PACKAGING_TARGET ? 'True' : 'False'], $code);
        $target = app(RemoteServerConnections::class)->target($server);
        $result = app(RemoteTransportResolver::class)->for($target)->run($target, "sudo python3 - <<'PY'\n".$code."\nPY\n", 30);
        if ($result->exitCode !== 0) {
            Log::warning('Backup verification selection failed', ['execution_id' => $execution->id,
                'exit_code' => $result->exitCode, 'transport_error' => $result->errorCode,
                'diagnostic' => app(SensitiveValueRedactor::class)->redactString(mb_substr($result->stderr, -2000))]);
            throw new ToolOperationBlocked('No se pudo aplicar el modo de comprobación; se conservan la copia y su evidencia.');
        }
        AuditLog::query()->create(['actor_id' => $actor->id, 'project_id' => $execution->project_id, 'execution_id' => $execution->id,
            'action' => 'CONSOLIDATOR_BACKUP_VERIFICATION_SELECTED', 'payload' => [...$choice, 'result' => json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR)]]);
    }
}
