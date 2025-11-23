<?php
session_start();
include 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];

// Handle "Buy Now" from home.php (single product direct purchase)
if (isset($_POST['buy_now']) && isset($_POST['product_id'])) {
    $product_id = intval($_POST['product_id']);
    $quantity = isset($_POST['quantity']) ? intval($_POST['quantity']) : 1;
    
    // Validate quantity
    if ($quantity < 1) {
        echo "error: Invalid quantity";
        exit();
    }
    
    // Check if product exists and is available
    $check_sql = "SELECT id, availability FROM products WHERE id = ?";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("i", $product_id);
    $check_stmt->execute();
    $result = $check_stmt->get_result();
    
    if ($result->num_rows === 0) {
        echo "error: Product not found";
        exit();
    }
    
    $product = $result->fetch_assoc();
    if ($product['availability'] !== 'Available') {
        echo "error: Product not available";
        exit();
    }
    
    // Insert order into orders table
    $sql = "INSERT INTO orders (user_id, product_id, quantity, status, order_date) 
            VALUES (?, ?, ?, 'Pending', NOW())";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iii", $user_id, $product_id, $quantity);
    
    if ($stmt->execute()) {
        echo "success";
    } else {
        echo "error: Could not place order";
    }
    exit();
}

// Handle "Proceed to Checkout" from my_cart.php (multiple selected items)
if (isset($_POST['cart_ids']) && is_array($_POST['cart_ids']) && count($_POST['cart_ids']) > 0) {
    $cart_ids = $_POST['cart_ids'];
    $product_ids = isset($_POST['product_ids']) ? $_POST['product_ids'] : [];
    $quantities = isset($_POST['quantities']) ? $_POST['quantities'] : [];
    
    $success_count = 0;
    $error_messages = [];
    
    // Start transaction for data integrity
    $conn->begin_transaction();
    
    try {
        foreach ($cart_ids as $cart_id) {
            $cart_id = intval($cart_id);
            
            // Validate that we have product_id and quantity for this cart item
            if (!isset($product_ids[$cart_id]) || !isset($quantities[$cart_id])) {
                throw new Exception("Missing product data for cart item");
            }
            
            $product_id = intval($product_ids[$cart_id]);
            $quantity = intval($quantities[$cart_id]);
            
            // Validate quantity
            if ($quantity < 1) {
                throw new Exception("Invalid quantity for product");
            }
            
            // Verify the cart item belongs to this user
            $verify_sql = "SELECT c.id, p.availability 
                          FROM cart c 
                          JOIN products p ON c.product_id = p.id 
                          WHERE c.id = ? AND c.user_id = ?";
            $verify_stmt = $conn->prepare($verify_sql);
            $verify_stmt->bind_param("ii", $cart_id, $user_id);
            $verify_stmt->execute();
            $verify_result = $verify_stmt->get_result();
            
            if ($verify_result->num_rows === 0) {
                throw new Exception("Cart item not found or unauthorized");
            }
            
            $cart_item = $verify_result->fetch_assoc();
            if ($cart_item['availability'] !== 'Available') {
                throw new Exception("Product no longer available");
            }
            
            // Insert into orders table
            $insert_sql = "INSERT INTO orders (user_id, product_id, quantity, status, order_date) 
                          VALUES (?, ?, ?, 'Pending', NOW())";
            $insert_stmt = $conn->prepare($insert_sql);
            $insert_stmt->bind_param("iii", $user_id, $product_id, $quantity);
            
            if (!$insert_stmt->execute()) {
                throw new Exception("Failed to create order");
            }
            
            // Delete from cart after successful order placement
            $delete_sql = "DELETE FROM cart WHERE id = ? AND user_id = ?";
            $delete_stmt = $conn->prepare($delete_sql);
            $delete_stmt->bind_param("ii", $cart_id, $user_id);
            
            if (!$delete_stmt->execute()) {
                throw new Exception("Failed to remove item from cart");
            }
            
            $success_count++;
        }
        
        // Commit transaction
        $conn->commit();
        
        // Redirect to orders page with success message
        $_SESSION['order_success'] = "Successfully placed {$success_count} order(s)!";
        header("Location: orders.php");
        exit();
        
    } catch (Exception $e) {
        // Rollback transaction on error
        $conn->rollback();
        
        // Redirect back to cart with error message
        $_SESSION['order_error'] = "Error placing order: " . $e->getMessage();
        header("Location: my_cart.php");
        exit();
    }
}

// If no valid POST data was submitted, redirect to cart
$_SESSION['order_error'] = "No items selected for checkout";
header("Location: my_cart.php");
exit();
?>