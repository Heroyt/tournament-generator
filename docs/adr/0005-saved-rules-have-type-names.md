# Saved rules have type names, never class names

A saved tournament contains its pairings, progression rules, ranking rules and conditions. Each of them has a short type name and turns itself into plain data. An application names its own rule classes when it loads a tournament. In 0.x, an import file named a PHP class and the library created an object of it, so a file from somebody else could create any object.
