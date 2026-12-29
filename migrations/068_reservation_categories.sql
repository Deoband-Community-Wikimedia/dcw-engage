-- A reservation belongs to a budget category, so the Budget tab can count it. NULL: not chosen yet. Safe to re-run.
ALTER TABLE `finance_reservations`
  ADD COLUMN IF NOT EXISTS `category_id` int(10) UNSIGNED DEFAULT NULL AFTER `name`,
  ADD COLUMN IF NOT EXISTS `component` enum('project','staff') DEFAULT NULL AFTER `category_id`;

-- Reservations made from an organiser's request already have a category there.
UPDATE `finance_reservations` r
  JOIN `finance_fund_requests` q ON q.project_id = r.project_id AND q.status = 'Reserved'
       AND q.name = r.name AND q.reserved_paise = r.amount_paise AND q.planned_on = r.planned_on
  JOIN `finance_categories` c ON c.id = q.category_id
   SET r.category_id = c.id, r.component = IF(c.name = 'Staff related expenses', 'staff', 'project')
 WHERE r.category_id IS NULL;
