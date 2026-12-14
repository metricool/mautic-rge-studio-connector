Feature: The plugin's tables exist after every plugin reload
  In order to update the plugin without running anything by hand
  As a Mautic administrator
  I want a plugin reload to create every table a newer version of the plugin adds

  Scenario: An update creates the tables added since the install
    Given the plugin is installed at version 1.0.0 with only its design table
    When the plugin files of version 1.1.0 are deployed and Mautic reloads its plugins
    Then the tag rule tables exist
    And they are the same as on a fresh install

  Scenario: An update creates the segment tables of the tag rules
    Given the plugin is installed at version 1.1.0 with its design and tag rule tables
    When the plugin files of version 1.2.0 are deployed and Mautic reloads its plugins
    Then the tag rule segment tables exist
    And the tag rules and the values they wrote are kept

  Scenario: Tables that exist are kept with their rows
    Given the tag rule table holds a rule
    When Mautic reloads its plugins
    Then the rule is still there

  Scenario: An install after the plugin row was deleted creates a missing table
    Given the plugin row was deleted and one of its tables is missing
    When Mautic reloads its plugins
    Then the missing table exists
