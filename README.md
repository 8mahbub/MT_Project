# Media Trade Client and Item Pages

This is the Media Trade workspace. The interface is in English. The dashboard is the project overview; Clients, Items, Employees, and Task Orders each have separate list and add/edit pages. There is no item category section.

## Run with XAMPP

1. Start Apache and MySQL in XAMPP.
2. Confirm the database `db_project_mt` exists.
3. If your MySQL login is not the XAMPP default, edit `config/database.php`.
4. Open `http://localhost/mt_project/` in a browser. After signing in, the Dashboard opens first.

The `companies`, `customers`, `items`, `departments`, `employees`, Task Order, and bill tables are created automatically when a page is first opened. The Task Order and bill tables use the `mt_` prefix to avoid colliding with existing tables in the database. You can also run `database.sql` in phpMyAdmin while using `db_project_mt`.

## What is included

- Clients opens the All Clients list. Use “Add a Client” to open the client form.
- Customer name, designation, company, mobile numbers, email, and notes.
- Company search with saved company names.
- Double-click the company search field or use the plus button to add company details.
- A saved company is automatically selected for the customer form.
- Client forms support adding and editing; the list supports searching, viewing, and deleting.
- Items opens the All Items list. Use “Add an Item” to open the item form. Items have a description, unit, and price.
- Employees opens the All Employees list. Use “Add an Employee” to enter a name, address, mobile, and department.
- Departments are searchable like companies. Each department stores its name, key activities, and description.
- Task Orders has a task order register and form with client selection, backend-created timestamp, delivery date/location, editable item rows, size-based square-foot calculations, quantities, rates, and totals.
- Bills can be created from one or more task orders for the same company. Matching item names, descriptions, sizes, and units are combined, with the highest source rate used by default. Bill quantities are allocated through the selected task orders in order, while unit rates can be edited on the bill form.
- Task Orders show pending, partially billed, or fully billed status; their item view tracks billed quantities, remaining quantities, and bill references. Task Order item identities are retained during edits so later quantity increases become billable again.
- Employees includes a Department work board. A department shows only active Task Orders that still have unbilled quantity and undelivered quantity; fully billed, fully delivered, completed, and cancelled orders are excluded.
- Assign individual Task Order items to one or more employees across any departments tagged on the order. Employee details display only Pending and In Progress assignments in a table. Progress notes and status history can be added from Employee details or the Task Order view; Task Order view lists assignments by department and employee.
- Task Orders include a separate production status: Open, In Progress, On Hold, Completed, or Cancelled. Existing databases add this field and the employee assignment table automatically when the app is opened.
