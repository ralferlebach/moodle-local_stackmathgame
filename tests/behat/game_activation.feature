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

  # Runs in a real browser: an advcheckbox is a hidden "0" and a checkbox of the same name, and
  # the browserless driver keeps only the checkbox, so unticking it posted no value at all and
  # the form kept the stored one. A browser posts the hidden "0", as a teacher's does.
  @javascript
  Scenario: Switching the game off again returns the plain quiz
    Given the STACK Math Game is enabled for quiz "Game Quiz"
    And I log in as "teacher1"
    And I am on the "Game Quiz" "local_stackmathgame > Game settings" page
    And I set the field "Enable game layer" to "0"
    And I press "Save changes"
    Then I should see "Changes saved"
    And the field "Enable game layer" matches value "0"
    And I log out
    When I log in as "student1"
    And I am on the "Game Quiz" "mod_quiz > View" page
    And I press "Attempt quiz"
    # With JavaScript the engine lifts the pending mark itself, so its absence alone would pass
    # for a running game too: neither the early frame nor a started game may be there.
    Then "body.smg-game-pending" "css_element" should not exist
    And "body.smg-game-ready" "css_element" should not exist
    And "#smg-early-status" "css_element" should not exist
