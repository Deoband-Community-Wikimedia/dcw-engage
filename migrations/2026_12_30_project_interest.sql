-- Project ledger: bank interest as money in. Safe to re-run.
ALTER TABLE `finance_releases`
  MODIFY COLUMN `component` enum('project','staff','interest') NOT NULL;
