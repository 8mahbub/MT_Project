# MT Project version history

Repository: https://github.com/8mahbub/MT_Project (private), branch main.

After completing authorized project changes, review the changed source files for secrets and personal data, then commit and push to this repository. Preserve unrelated user changes. Report the commit link or any sync failure.

The project workspace may prohibit writing its .git directory. The local Git index is at C:\workspace\MT_Project_sync\.git, with work tree C:\xampp\htdocs\MT_Project. Use git -c core.fsmonitor=false with --git-dir and --work-tree. If the local credential helper cannot push, use the connected GitHub integration. Read the current main branch head first, preserve remote changes, create a tree and commit, then update the ref without force.

Exclude credentials, live database dumps, uploads and local backups from source commits. database.sql is a schema file. Use a separately encrypted process for database and uploaded data backups. Never commit encryption keys.
