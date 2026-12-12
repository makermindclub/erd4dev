CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(100));
CREATE TABLE orders (
    id INTEGER PRIMARY KEY,
    created_by INTEGER NOT NULL REFERENCES users(id),
    updated_by INTEGER REFERENCES users(id),
    approved_by INTEGER REFERENCES users(id)
);
CREATE TABLE categories (
    id INTEGER PRIMARY KEY,
    parent_id INTEGER REFERENCES categories(id),
    reviewer_id INTEGER REFERENCES categories(id),
    name VARCHAR(100)
);
CREATE TABLE items (id INTEGER PRIMARY KEY, name VARCHAR(100));
CREATE TABLE order_items (
    id INTEGER PRIMARY KEY,
    order_id INTEGER REFERENCES orders(id),
    item_id INTEGER REFERENCES items(id),
    quantity INTEGER,
    UNIQUE(order_id, item_id)
);
