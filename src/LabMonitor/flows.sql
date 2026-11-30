SELECT family, project, action, state, target, machine_id, job_id, created_at, started_at, finished_at
FROM (
    SELECT 'project' AS family, dm_remote_project_job.project_id AS project,
           dm_remote_project_job.operation AS action, dm_remote_project_job.state AS state,
           dm_machine.name AS target, dm_machine.id AS machine_id, dm_remote_project_job.id AS job_id, dm_remote_project_job.created_at,
           dm_remote_project_job.claimed_at AS started_at, dm_remote_project_job.finished_at
    FROM dm_remote_project_job
    LEFT JOIN dm_machine ON dm_machine.id=dm_remote_project_job.machine_id
    WHERE dm_remote_project_job.state IN ('queued','preparing','leased','claimed','running')
       OR COALESCE(dm_remote_project_job.finished_at,dm_remote_project_job.claimed_at,dm_remote_project_job.created_at)
          >= UTC_TIMESTAMP()-INTERVAL 24 HOUR
    UNION ALL
    SELECT 'readonly',V_DEPLOYMENTHISTORY.project_id,dm_remote_readonly_job.action_name,dm_remote_readonly_job.state,
           dm_machine.name,dm_machine.id,dm_remote_readonly_job.id,dm_remote_readonly_job.created_at,dm_remote_readonly_job.claimed_at,dm_remote_readonly_job.finished_at
    FROM dm_remote_readonly_job
    LEFT JOIN dm_machine ON dm_machine.id=dm_remote_readonly_job.machine_id
    LEFT JOIN V_DEPLOYMENTHISTORY ON V_DEPLOYMENTHISTORY.id=dm_remote_readonly_job.deployment_id
    WHERE dm_remote_readonly_job.state IN ('queued','preparing','leased','claimed','running')
       OR COALESCE(dm_remote_readonly_job.finished_at,dm_remote_readonly_job.claimed_at,dm_remote_readonly_job.created_at)
          >= UTC_TIMESTAMP()-INTERVAL 24 HOUR
    UNION ALL
    SELECT 'hosting',V_DEPLOYMENTHISTORY.project_id,dm_remote_hosting_job.action_name,dm_remote_hosting_job.state,
           dm_machine.name,dm_machine.id,dm_remote_hosting_job.id,dm_remote_hosting_job.created_at,dm_remote_hosting_job.claimed_at,dm_remote_hosting_job.finished_at
    FROM dm_remote_hosting_job
    LEFT JOIN dm_machine ON dm_machine.id=dm_remote_hosting_job.machine_id
    LEFT JOIN V_DEPLOYMENTHISTORY ON V_DEPLOYMENTHISTORY.id=dm_remote_hosting_job.deployment_id
    WHERE dm_remote_hosting_job.state IN ('queued','preparing','leased','claimed','running')
       OR COALESCE(dm_remote_hosting_job.finished_at,dm_remote_hosting_job.claimed_at,dm_remote_hosting_job.created_at)
          >= UTC_TIMESTAMP()-INTERVAL 24 HOUR
    UNION ALL
    SELECT 'scheduler',V_DEPLOYMENTHISTORY.project_id,dm_job.action_id,dm_job.status,
           dm_machine.name,dm_machine.id,dm_job.id,dm_job.created_at,NULL,
           CASE WHEN dm_job.status NOT IN ('queued','leased','running') THEN dm_job.updated_at END
    FROM dm_job
    LEFT JOIN V_DEPLOYMENTHISTORY ON V_DEPLOYMENTHISTORY.id=dm_job.deployment_id
    LEFT JOIN dm_machine ON dm_machine.id=V_DEPLOYMENTHISTORY.machine_id
    WHERE dm_job.status IN ('queued','leased','running') OR dm_job.updated_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
) AS job_stream
ORDER BY CASE WHEN state IN ('queued','preparing','claimed','leased','running') THEN 0 ELSE 1 END,
         COALESCE(finished_at,started_at,created_at) DESC, target, action
LIMIT 120
