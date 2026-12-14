@local @local_stackmathgame
Feature: Switching the game on for a quiz, end to end
  As an editing teacher
  I want to switch the game on through the game settings
  So that my students play the quiz as a game

  # Issue #3: the positive path, through the interface. The attempt page is rendered in the game's
  # early frame (issue #20) - a server-side mark that needs no JavaScript to check - only when the
  # game really runs for that quiz.

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email               |
      | teacher1 | Teacher   | One      | teacher@example.com |
      | student1 | Student   | One      | student@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity | course | name      | idnumber | preferredbehaviour | questionsperpage |
      | quiz     | C1     | Game Quiz | quiz1    | stackmathgame      | 1                |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype | name      | template |
      | Test questions   | stack | Scene one | test3    |
      | Test questions   | stack | Scene two | test3    |
    And quiz "Game Quiz" contains the following questions:
      | question  | page |
      | Scene one | 1    |
      | Scene two | 2    |
    And the STACK CAS is ready

  Scenario: A teacher switches the game on and the student's attempt runs as a game
    Given I log in as "student1"
    And I am on the "Game Quiz" "mod_quiz > View" page
    And I press "Attempt quiz"
    Then "body.smg-game-pending" "css_element" should not exist
    And I log out
    When I log in as "teacher1"
    And I am on the "Game Quiz" "local_stackmathgame > Game settings" page
    And I set the field "Enable game layer" to "1"
    And I press "Save changes"
    Then I should see "Changes saved"
    And the field "Enable game layer" matches value "1"
    And I log out
    When I log in as "student1"
    And I am on the "Game Quiz" "mod_quiz > View" page
    And I press "Continue your attempt"
    Then "body.smg-game-pending" "css_element" should exist
    And "#smg-early-status" "css_element" should exist

  Scenario: Switching the game off again returns the plain quiz
    Given the STACK Math Game is enabled for quiz "Game Quiz"
    And I log in as "teacher1"
    And I am on the "Game Quiz" "local_stackmathgame > Game settings" page
    And I set the field "Enable game layer" to "0"
    And I press "Save changes"
    And I log out
    When I log in as "student1"
    And I am on the "Game Quiz" "mod_quiz > View" page
    And I press "Attempt quiz"
    Then "body.smg-game-pending" "css_element" should not exist
