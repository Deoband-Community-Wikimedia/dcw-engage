-- The contest's event page on dcwwiki.org, if it has one, so the home page does not list the same thing twice.
ALTER TABLE `contests`
  ADD COLUMN IF NOT EXISTS `wiki_page` varchar(255) NOT NULL DEFAULT '';
