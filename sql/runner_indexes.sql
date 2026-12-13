ALTER TABLE taixue_wangke_order
  ADD INDEX runner_idx_platform_cid_status_next (runner_platform, cid, runner_status, dockstatus, runner_next_run_at, runner_attempts, oid),
  ADD INDEX runner_idx_account_active (runner_platform, cid, user(64), runner_status, dockstatus, oid),
  ADD INDEX runner_idx_worker_claim (runner_worker_id, runner_status, oid);
