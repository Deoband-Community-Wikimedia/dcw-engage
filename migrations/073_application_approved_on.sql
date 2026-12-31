-- The day the funder approved a project, which is not always the day it was recorded.
ALTER TABLE `project_applications` ADD COLUMN `approved_on` date DEFAULT NULL;
